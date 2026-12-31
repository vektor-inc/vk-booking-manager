<?php
/**
 * Handles Booking post type admin UI and meta persistence.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use VKBookingManager\Common\Nomination_Min_Guests_Message;
use VKBookingManager\Common\Reservation_Page_Url;
use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\Attendees\Booking_Attendee_Display;
use VKBookingManager\Attendees\Booking_Attendee_Resolver;
use VKBookingManager\Auth\Email_Verification;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Common\Booking_Price;
use VKBookingManager\Common\Booking_Price_Display;
use VKBookingManager\Common\Price_Tiers;
use VKBookingManager\Common\Staff_Conflict_Detector;
use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\Integrations\Booking_Event_Dispatcher;
use VKBookingManager\Integrations\GoogleCalendar\Google_Calendar_Event_Sync;
use VKBookingManager\Notifications\Booking_Notification_Service;
use VKBookingManager\PostTypes\Booking_Post_Type;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Resources\Resource_Tag_Taxonomy;
use VKBookingManager\Staff\Staff_Editor;
use WP_Post;
use WP_Query;
use VKBookingManager\Common\Customer_Address;
use WP_User;
use function admin_url;
use function get_edit_post_link;
use function get_edit_user_link;
use function get_userdata;
use function vkbm_get_base_resource_label_singular;
use function number_format_i18n;

/**
 * Handles Booking post type admin UI and meta persistence.
 */
class Booking_Admin {
	/**
	 * 一覧・予約表の描画中に使い回す設定値。予約1件ごとに読み直さないよう、最初の1回だけ読む。
	 *
	 * @var array<string,mixed>|null
	 */
	private $display_settings = null;

	/**
	 * 描画中に使い回す設定値を返す。
	 *
	 * @return array<string,mixed> 設定値。
	 */
	private function get_display_settings(): array {
		if ( null === $this->display_settings ) {
			$this->display_settings = ( new Settings_Repository() )->get_settings();
		}
		return $this->display_settings;
	}

	private const NONCE_ACTION = 'vkbm_booking_meta';
	private const NONCE_NAME   = '_vkbm_booking_meta_nonce';

	/**
	 * 予約者検索の Ajax アクション名（nonce アクション名にも同じ値を使う）。
	 */
	private const RESERVER_SEARCH_ACTION = 'vkbm_search_reservers';

	private const META_DATE_START  = '_vkbm_booking_service_start';
	private const META_DATE_END    = '_vkbm_booking_service_end';
	private const META_RESOURCE_ID = '_vkbm_booking_resource_id';
	// #431: 予約時に指定したリソースタグ（希望タグ）のターム ID 配列。
	private const META_RESOURCE_TAG_IDS       = '_vkbm_booking_resource_tag_ids';
	private const META_SERVICE_ID             = '_vkbm_booking_service_id';
	private const META_CUSTOMER               = '_vkbm_booking_customer_name';
	private const META_ATTENDEE_NAME          = '_vkbm_booking_attendee_name';
	private const META_CUSTOMER_TEL           = '_vkbm_booking_customer_tel';
	private const META_CUSTOMER_MAIL          = '_vkbm_booking_customer_email';
	private const META_ATTACHMENTS            = '_vkbm_booking_attachment_ids';
	private const META_ATTACHMENT_UPLOAD_FLAG = '_vkbm_booking_uploaded_attachment';
	private const META_STATUS                 = '_vkbm_booking_status';
	private const META_NOTE                   = '_vkbm_booking_note';
	private const META_INTERNAL_NOTE          = '_vkbm_booking_internal_note';
	private const META_NOMINATION_FEE         = '_vkbm_booking_nomination_fee';
	private const META_BASE_TOTAL_PRICE       = '_vkbm_booking_base_total_price';
	private const META_BILLED_TOTAL_PRICE     = '_vkbm_booking_billed_total_price';
	private const META_IS_PREFERRED           = '_vkbm_booking_is_staff_preferred';
	private const META_TOTAL_END              = '_vkbm_booking_total_end';
	private const META_SERVICE_BASE_PRICE     = '_vkbm_booking_service_base_price';
	private const META_GUESTS                 = '_vkbm_booking_guests';
	private const META_GUEST_TIERS            = '_vkbm_booking_guest_tiers';

	/**
	 * 更新前にアップロードした履歴画像の添付を非公開へ切り替える一度きりの処理が終わったことを記録する option 名。
	 * 管理画面の表示のたびに読むため autoload を有効にして保存する。
	 */
	public const OPTION_ATTACHMENTS_PRIVATE_DONE = 'vkbm_booking_attachments_private_done';

	/**
	 * 履歴画像の添付を非公開へ切り替える処理で、1回の問い合わせで取り出す添付の件数。
	 */
	private const ATTACHMENTS_PRIVATE_BATCH_SIZE = 100;

	/**
	 * 履歴画像の添付を非公開へ切り替える処理で、1回のリクエストで繰り返す問い合わせの上限回数。
	 * 件数の上限は ATTACHMENTS_PRIVATE_BATCH_SIZE との積（100 × 5 = 500 件）になり、残りは次のリクエストで続ける。
	 */
	private const ATTACHMENTS_PRIVATE_MAX_BATCHES_PER_REQUEST = 5;

	/**
	 * 予約の編集画面からアップロードしたファイルに付けるランダムな名前の長さ（拡張子を除く）。
	 * ランダムなバイト列を 16 進数にして作るため、偶数にすること。
	 */
	private const UPLOAD_RANDOM_FILENAME_LENGTH = 24;

	private const STATUS_CONFIRMED              = 'confirmed';
	private const STATUS_PENDING                = 'pending';
	private const STATUS_CANCELLED              = Staff_Conflict_Detector::STATUS_CANCELLED;
	private const STATUS_NO_SHOW                = Staff_Conflict_Detector::STATUS_NO_SHOW;
	private const ADMIN_NOTICE_QUERY_VAR        = 'vkbm_booking_staff_conflict';
	private const ADMIN_NOTICE_TRANSIENT_PREFIX = 'vkbm_booking_staff_conflict_';
	private const ADMIN_NOTICE_TYPE_ERROR       = 'error';
	private const ADMIN_NOTICE_TYPE_WARNING     = 'warning';

	/**
	 * Notification service.
	 *
	 * @var Booking_Notification_Service|null
	 */
	private $notification_service;

	/**
	 * 予約の状態変化を外部連携へ橋渡しするディスパッチャー（#474）。
	 *
	 * @var Booking_Event_Dispatcher
	 */
	private $event_dispatcher;

	/**
	 * Google カレンダー連携の同期処理（issue #476）。未注入（無料版・Pro 版でも連携が
	 * 使える状態でない場合）は null になり、予約編集画面には何も表示しない。
	 *
	 * @var Google_Calendar_Event_Sync|null
	 */
	private $google_calendar_event_sync;

	/**
	 * 管理通知のリダイレクトクエリ付与フィルタを多重登録しないためのフラグ。
	 *
	 * @var bool
	 */
	private $notice_redirect_filter_added = false;

	/**
	 * save_post() が同じ投稿IDに対して自分自身の中で再入していないかを示す集合（#477 再入ガード）。
	 *
	 * save_post() の中では、担当者（投稿者）の変更やタイトル自動補完のために
	 * wp_update_post() を呼んでいる。wp_update_post() は保存対象の投稿タイプに
	 * 紐づく save_post_{$post_type} フックを再度発火させるため、これらの
	 * wp_update_post() 呼び出しは save_post() 自身を入れ子で呼び出す（再入）。
	 * 保存中の投稿IDをこの配列に記録しておくことで、同じ投稿IDに対する
	 * 入れ子側の実行だけをすぐに return させ、通知メール送信
	 * （Booking_Notification_Service::handle_status_transition）が
	 * 1回の保存操作につき複数回走らないようにする。
	 *
	 * #477 レビュー対応（安藤さん指摘）: 単一の bool フラグだと、投稿IDを区別できず
	 * 「予約Aの保存中に予約Bを保存する」経路が将来入った場合にBの保存が黙って
	 * 丸ごと落ちてしまう。保存中の投稿IDをキーにした連想配列にすることで、
	 * 同じ投稿IDの再入だけをガードし、別の投稿IDの保存には影響しないようにする。
	 *
	 * @var array<int, bool>
	 */
	private $saving_post_ids = array();

	/**
	 * Constructor.
	 *
	 * @param Booking_Notification_Service|null $notification_service       Notification handler.
	 * @param Booking_Event_Dispatcher|null     $event_dispatcher           予約の状態変化を外部連携へ橋渡しするディスパッチャー。
	 * @param Google_Calendar_Event_Sync|null   $google_calendar_event_sync Google カレンダー連携の同期処理（issue #476）。
	 */
	public function __construct(
		?Booking_Notification_Service $notification_service = null,
		?Booking_Event_Dispatcher $event_dispatcher = null,
		?Google_Calendar_Event_Sync $google_calendar_event_sync = null
	) {
		$this->notification_service       = $notification_service;
		$this->event_dispatcher           = $event_dispatcher ?? new Booking_Event_Dispatcher();
		$this->google_calendar_event_sync = $google_calendar_event_sync;
	}

	/**
	 * Register admin hooks.
	 */
	public function register(): void {
		( new Booking_List_Search() )->register();
		( new Guest_Booking_Admin() )->register();
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . Booking_Post_Type::POST_TYPE, array( $this, 'save_post' ), 10, 2 );
		add_action( 'save_post_' . Booking_Post_Type::POST_TYPE, array( $this, 'save_quick_edit' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_quick_edit_assets' ) );
		add_action( 'wp_ajax_vkbm_conflicting_staff', array( $this, 'ajax_conflicting_staff' ) );
		add_action( 'wp_ajax_' . self::RESERVER_SEARCH_ACTION, array( $this, 'ajax_search_reservers' ) );
		add_action( 'admin_menu', array( $this, 'register_reservation_page_menu' ) );
		add_action( 'admin_notices', array( $this, 'render_staff_conflict_notice' ) );
		add_filter( 'manage_' . Booking_Post_Type::POST_TYPE . '_posts_columns', array( $this, 'register_columns' ) );
		add_action( 'manage_' . Booking_Post_Type::POST_TYPE . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		// issue #507: 予約者がメール未確認（'manual'）の場合、予約タイトル横に状態を表示する.
		add_filter( 'display_post_states', array( $this, 'add_email_unconfirmed_post_state' ), 10, 2 );
		add_filter( 'manage_edit-' . Booking_Post_Type::POST_TYPE . '_sortable_columns', array( $this, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( $this, 'handle_sortable_query' ) );
		add_action( 'quick_edit_custom_box', array( $this, 'render_quick_edit_fields' ), 10, 2 );
		add_action( 'add_meta_boxes_' . Booking_Post_Type::POST_TYPE, array( $this, 'remove_author_meta_box' ), 100 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'filter_booking_attachment_metadata' ), 10, 2 );
		add_filter( 'wp_editor_set_quality', array( $this, 'filter_booking_upload_quality' ), 10, 2 );
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'filter_booking_upload_filename' ) );
		add_filter( 'wp_insert_attachment_data', array( $this, 'filter_booking_attachment_insert_data' ), 10, 4 );
		// 受け取る引数を 0 にしているのは、admin_init が渡す空文字が件数の引数に入らないようにするため（変えると型エラーになる）。
		add_action( 'admin_init', array( $this, 'maybe_make_existing_booking_attachments_private' ), 10, 0 );
	}

	/**
	 * Register a "Reservation Page" submenu under the booking post type.
	 */
	public function register_reservation_page_menu(): void {
		$url = Reservation_Page_Url::get_url( ( new Settings_Repository() )->get_settings() );

		if ( '' === $url ) {
			$url = admin_url( 'admin.php?page=vkbm-provider-settings&tab=system#vkbm-reservation-page-url' );
		}

		$parent_slug = 'edit.php?post_type=' . Booking_Post_Type::POST_TYPE;
		$menu_slug   = 'vkbm-reservation-page';

		add_submenu_page(
			$parent_slug,
			__( 'Reservation Page', 'vk-booking-manager' ),
			__( 'Reservation Page', 'vk-booking-manager' ),
			Capabilities::MANAGE_PROVIDER_SETTINGS,
			$menu_slug,
			'__return_null'
		);

		$this->replace_submenu_url( $parent_slug, $menu_slug, $url );
	}

	/**
	 * Replace submenu slug with an absolute URL for direct navigation.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @param string $menu_slug   Submenu slug to replace.
	 * @param string $url         Destination URL.
	 */
	private function replace_submenu_url( string $parent_slug, string $menu_slug, string $url ): void {
		if ( '' === $url ) {
			return;
		}

		global $submenu;
		if ( ! isset( $submenu[ $parent_slug ] ) ) {
			return;
		}

		foreach ( $submenu[ $parent_slug ] as $index => $item ) {
			if ( isset( $item[2] ) && $menu_slug === $item[2] ) {
				// 管理メニューのサブメニューURLを意図的に差し替えるため、グローバル上書きを許可する。
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentionally rewriting the admin submenu URL.
				$submenu[ $parent_slug ][ $index ][2] = $url;
				break;
			}
		}
	}

	/**
	 * Enqueue admin assets for booking edit screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || Booking_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		// 予約編集画面の独自 UI 用 CSS を読み込む。
		wp_enqueue_style( Common_Styles::ADMIN_HANDLE );

		wp_enqueue_media();
		wp_enqueue_script(
			'vkbm-booking-admin',
			VKBM_PLUGIN_DIR_URL . 'assets/js/booking-admin.js',
			array(),
			VKBM_VERSION,
			true
		);

		// 予約者の検索・変更 UI。vkbmBookingAdmin（上の Ajax 設定）を使うため後から読み込む。
		wp_enqueue_script(
			'vkbm-booking-reserver-search',
			VKBM_PLUGIN_DIR_URL . 'assets/js/booking-reserver-search.js',
			array( 'vkbm-booking-admin' ),
			VKBM_VERSION,
			true
		);

		// 日時変更時に競合スタッフを再判定するための Ajax 設定を渡す。
		$current_post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen context, not a form action.
		wp_localize_script(
			'vkbm-booking-admin',
			'vkbmBookingAdmin',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'action'   => 'vkbm_conflicting_staff',
				'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
				'postId'   => $current_post_id,
				'reserver' => array(
					'action' => self::RESERVER_SEARCH_ACTION,
					'nonce'  => wp_create_nonce( self::RESERVER_SEARCH_ACTION ),
					'limit'  => Reserver_Search::MAX_RESULTS,
					'i18n'   => $this->get_reserver_search_strings(),
				),
			)
		);
	}

	/**
	 * 予約者検索の UI（JavaScript）で表示する文言を返す。
	 *
	 * @return array<string, string>
	 */
	private function get_reserver_search_strings(): array {
		return array(
			'currentReserver' => __( 'Current reserver', 'vk-booking-manager' ),
			'searching'       => __( 'Searching…', 'vk-booking-manager' ),
			/* translators: %d: number of users found */
			'foundSingular'   => _n( '%d user found.', '%d users found.', 1, 'vk-booking-manager' ),
			/* translators: %d: number of users found */
			'foundPlural'     => _n( '%d user found.', '%d users found.', 2, 'vk-booking-manager' ),
			/* translators: %d: maximum number of users shown */
			'tooMany'         => __( 'Showing the first %d users. Enter more of the name or email address to narrow the results.', 'vk-booking-manager' ),
			'notFound'        => __( 'No users found. Try a different name or email address.', 'vk-booking-manager' ),
			'error'           => __( 'Could not search users. Check your connection and search again.', 'vk-booking-manager' ),
			'sessionExpired'  => __( 'Your session may have expired. Reload the page and try again.', 'vk-booking-manager' ),
			/* translators: 1: current reserver name, 2: newly selected reserver name */
			'changeNotice'    => __( 'Reserver will change from %1$s to %2$s when you save this reservation.', 'vk-booking-manager' ),
			/* translators: %s: newly selected reserver name */
			'setNotice'       => __( 'Reserver will be set to %s when you save this reservation.', 'vk-booking-manager' ),
			'restoreNotice'   => __( 'Reserver change cancelled.', 'vk-booking-manager' ),
		);
	}

	/**
	 * Ajax: 予約者の候補となるユーザーを検索する（予約編集画面の「予約者を変更」用）。
	 *
	 * 返す項目は ID・表示ラベル・メールアドレスに絞る。
	 */
	public function ajax_search_reservers(): void {
		// 権限と nonce を確認する。
		if ( ! current_user_can( 'list_users' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::RESERVER_SEARCH_ACTION ) ) {
			wp_send_json_error( array( 'message' => 'invalid_nonce' ), 403 );
		}

		// キーワードで検索して結果を返す。
		$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';

		wp_send_json_success( Reserver_Search::search( $keyword ) );
	}

	/**
	 * Ajax: 指定日時に競合するスタッフIDを返す（予約編集画面の配分プルダウン用）。
	 */
	public function ajax_conflicting_staff(): void {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => 'invalid_nonce' ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;

		if ( ! current_user_can( Capabilities::MANAGE_RESERVATIONS, $post_id ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$date       = isset( $_POST['date'] ) ? $this->sanitize_date( sanitize_text_field( wp_unslash( $_POST['date'] ) ) ) : '';
		$start_time = isset( $_POST['start_time'] ) ? $this->sanitize_time( sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) ) : '';
		$end_time   = isset( $_POST['end_time'] ) ? $this->sanitize_time( sanitize_text_field( wp_unslash( $_POST['end_time'] ) ) ) : '';

		$start = ( '' !== $date && '' !== $start_time ) ? $this->combine_datetime( $date, $start_time ) : '';
		$end   = ( '' !== $date && '' !== $end_time ) ? $this->combine_datetime( $date, $end_time ) : '';

		// 復元したメニューも担当候補の再判定に使う。
		$service_id = isset( $_POST['service_id'] ) ? $this->sanitize_service_id( absint( wp_unslash( $_POST['service_id'] ) ) ) : (int) get_post_meta( $post_id, self::META_SERVICE_ID, true );

		// #394: 定員2以上・指名OFFのメニューで残数判定に使う人数。
		// #394 レビュー対応: 料金区分が定義済みの予約は人数入力欄が無いため、JS は常に guests=1 を
		// 送ってくる。POST 値をそのまま使うと実人数より少ない残数不足しか検出できず、保存時にだけ
		// エラーになる誤誘導が起きるため、レンダリング側と対称に「保存済みの人数」を優先する。
		// 泊の予約と、定員1で固定された複数人の予約も入力欄が無いため、保存処理と同じ条件で固定する。
		$saved_guests  = max( 1, (int) get_post_meta( $post_id, self::META_GUESTS, true ) );
		$guests_locked = $saved_guests > 1 && 1 === Staff_Conflict_Detector::get_menu_capacity( (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) );
		if ( $guests_locked || $this->has_saved_guest_tiers( $post_id ) || Lodging_Booking::is_stay_booking( $post_id ) ) {
			$guests = $saved_guests;
		} else {
			$guests = isset( $_POST['guests'] ) ? max( 1, absint( wp_unslash( $_POST['guests'] ) ) ) : 1;
		}

		if ( Lodging_Booking::is_stay_booking( $post_id ) ) {
			$start = (string) get_post_meta( $post_id, self::META_DATE_START, true );
			$end   = (string) get_post_meta( $post_id, self::META_DATE_END, true );
		}
		$status = isset( $_POST['status'] ) ? $this->sanitize_status( sanitize_key( wp_unslash( $_POST['status'] ) ) ) : (string) get_post_meta( $post_id, self::META_STATUS, true );
		wp_send_json_success( $this->get_staff_conflict_preview( $post_id, $start, $end, $service_id, $guests, $status ) );
	}

	/**
	 * Enqueue Quick Edit JS for booking list table.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_quick_edit_assets( string $hook_suffix ): void {
		if ( 'edit.php' !== $hook_suffix ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || Booking_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		// 予約一覧・クイック編集の独自 UI の CSS（issue #659）。
		wp_enqueue_style( Common_Styles::ADMIN_HANDLE );

		// #477 植草さんレビュー対応（FAIL）: どの選択肢を disabled にすべきかの判定ロジックを
		// Jest でテストできる純粋関数として切り出したファイル。booking-quick-edit.js より先に
		// 読み込む必要があるため、依存として指定する。
		wp_enqueue_script(
			'vkbm-booking-quick-edit-status-guard',
			VKBM_PLUGIN_DIR_URL . 'assets/js/booking-quick-edit-status-guard.js',
			array(),
			VKBM_VERSION,
			true
		);

		wp_enqueue_script(
			'vkbm-booking-quick-edit',
			VKBM_PLUGIN_DIR_URL . 'assets/js/booking-quick-edit.js',
			array( 'jquery', 'inline-edit-post', 'vkbm-booking-quick-edit-status-guard' ),
			VKBM_VERSION,
			true
		);

		// #477 安藤さん・植草さんレビュー対応: クイック編集の保存は画面遷移せず
		// display_rows() を返して閉じるだけのため、redirect_post_location /
		// admin_notices を前提にした既存の通知の仕組み（push_admin_notice 等）は
		// クイック編集では利用者に一度も表示されない。担当スタッフ未割当のまま
		// 枠を消費するステータスへ変更しようとする操作を、保存が黙って中断される
		// 前（プルダウン選択の時点）で防ぐため、JS 側へ「枠を消費するステータス」
		// の一覧と、選べない理由・対処のリンク文言を渡す。サーバー側の
		// save_quick_edit() の保存中断ガードは多層防御としてそのまま残す。
		$target_statuses = array();
		foreach ( array_keys( $this->get_status_options() ) as $status_key ) {
			if ( self::is_staff_check_target_status( $status_key ) ) {
				$target_statuses[] = $status_key;
			}
		}
		wp_localize_script(
			'vkbm-booking-quick-edit',
			'vkbmBookingQuickEdit',
			array(
				'targetStatuses'    => $target_statuses,
				// #477 植草さんレビュー対応（任意）: 「現在選択中の値は disabled にしない」
				// 対応（shouldDisableStatusOption()）が入ったことで、この通知文だけを読むと
				// 「この」がどの選択肢を指すのか曖昧になった。disabled になっている選択肢への
				// 説明として読めば違和感はないが、「今のステータスは維持できる」という
				// 安心材料が書かれていなかったため、それを明記する言い回しへ変更する。
				/* translators: %s: resource label (singular), e.g. "staff". */
				'noticeMessage'     => sprintf( __( 'You can keep the current status, but assigning %s is required to select a different status here.', 'vk-booking-manager' ), vkbm_get_base_resource_label_singular() ),
				// 植草さんレビュー対応: リンク単体（スクリーンリーダーのリンク一覧読み上げ等）でも
				// 「何を」割り当てるのかが伝わるよう、既存の「Please assign at least one %s.」と
				// 同じ resource label を含める。vkbm_get_base_resource_label_singular() は自由入力の
				// ため、冠詞（a / an）を使うと語によって破綻する（例: "instructor" は "an" が必要）。
				// 既存の「Please assign at least one %s.」と同じく、冠詞を使わない言い回しにする。
				/* translators: %s: resource label (singular), e.g. "staff". */
				'noticeActionLabel' => sprintf( __( 'Assign %s from the edit screen', 'vk-booking-manager' ), vkbm_get_base_resource_label_singular() ),
			)
		);
	}

	/**
	 * Add booking meta box.
	 */
	public function add_meta_box(): void {
		add_meta_box(
			'vkbm-booking-details',
			__( 'Reservation details', 'vk-booking-manager' ),
			array( $this, 'render_meta_box' ),
			Booking_Post_Type::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Renders a notice when the reservation's customer is only manually approved
	 * (email delivery unconfirmed), with a button to the user edit screen.
	 *
	 * issue #507: Google カレンダー連携の notice と同じ位置・形式で出す。
	 *
	 * @param WP_Post $post Booking post.
	 */
	private function render_email_unconfirmed_notice( WP_Post $post ): void {
		$author_id = (int) $post->post_author;

		if ( $author_id <= 0 || Email_Verification::STATUS_MANUAL !== Email_Verification::get_status( $author_id ) ) {
			return;
		}

		$user_edit_url = get_edit_user_link( $author_id );
		?>
		<div class="notice notice-warning inline">
			<p><?php esc_html_e( 'This reservation customer has not confirmed their email address, so booking confirmations and change notices may not have reached them. Please contact them another way, such as by phone.', 'vk-booking-manager' ); ?></p>
			<?php if ( $user_edit_url ) : ?>
				<p>
					<a class="button button-secondary" href="<?php echo esc_url( $user_edit_url ); ?>">
						<?php esc_html_e( 'View user information', 'vk-booking-manager' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Adds an "Email unconfirmed" post state next to the booking title (issue #507).
	 *
	 * 予約タイトル横に、予約者（post_author）が 'manual'（手動承認・メール未確認）の
	 * 場合だけ表示する。
	 *
	 * @param array<string, string> $post_states Existing post states.
	 * @param WP_Post               $post        Post being listed.
	 * @return array<string, string>
	 */
	public function add_email_unconfirmed_post_state( array $post_states, WP_Post $post ): array {
		if ( Booking_Post_Type::POST_TYPE !== $post->post_type ) {
			return $post_states;
		}

		if ( Email_Verification::STATUS_MANUAL !== Email_Verification::get_status( (int) $post->post_author ) ) {
			return $post_states;
		}

		$post_states['vkbm_email_unconfirmed'] = __( 'Email unconfirmed', 'vk-booking-manager' );

		return $post_states;
	}

	/**
	 * 同じメールアドレスで予約時間が重なる予約番号を取得する。
	 *
	 * @param int $booking_id 表示中の予約 ID。
	 * @return int[] 重なる予約 ID。
	 */
	private function find_overlapping_guest_booking_ids( int $booking_id ): array {
		$email = (string) get_post_meta( $booking_id, '_vkbm_booking_customer_email', true );
		$start = (string) get_post_meta( $booking_id, Booking_Overlap::META_START, true );
		$end   = (string) get_post_meta( $booking_id, Booking_Overlap::META_TOTAL_END, true );
		if ( '' === $end ) {
			$end = (string) get_post_meta( $booking_id, Booking_Overlap::META_END, true );
		}
		if ( '' === $email || '' === $start || '' === $end ) {
			return array();
		}
		$query = new WP_Query(
			array(
				'post_type'      => Booking_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'fields'         => 'ids',
				'post__not_in'   => array( $booking_id ),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => '_vkbm_booking_customer_email',
						'value' => $email,
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => Booking_Overlap::META_STATUS,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => Booking_Overlap::META_STATUS,
							'value'   => array( Booking_Overlap::STATUS_CANCELLED, Booking_Overlap::STATUS_NO_SHOW ),
							'compare' => 'NOT IN',
						),
					),
					array(
						'key'     => Booking_Overlap::META_START,
						'value'   => $end,
						'compare' => '<',
						'type'    => 'DATETIME',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => Booking_Overlap::META_TOTAL_END,
							'value'   => $start,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
						array(
							'key'     => Booking_Overlap::META_END,
							'value'   => $start,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
					),
				),
			)
		);
		return array_map( 'intval', $query->posts );
	}

	/**
	 * Render booking meta box form.
	 *
	 * @param WP_Post $post Post.
	 */
	public function render_meta_box( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		$review_warnings = get_post_meta( $post->ID, '_vkbm_guest_review_warnings', true );
		if ( 'pending' === (string) get_post_meta( $post->ID, '_vkbm_booking_status', true ) && is_array( $review_warnings ) && $review_warnings ) {
			$warning_labels = array(
				'customer_flag' => __( 'This contact has a customer flag that blocks reservations.', 'vk-booking-manager' ),
				'overlap'       => (int) get_post_meta( $post->ID, '_vkbm_booking_nights', true ) > 0
					? __( 'Another stay overlaps for this email address.', 'vk-booking-manager' )
					: __( 'Another reservation overlaps for this email address.', 'vk-booking-manager' ),
				'booking_limit' => __( 'The per-customer reservation limit has been exceeded.', 'vk-booking-manager' ),
			);
			echo '<div class="vkbm-alert vkbm-alert__warning" role="status"><strong>' . esc_html__( 'Needs review', 'vk-booking-manager' ) . '</strong><ul>';
			foreach ( $review_warnings as $warning ) {
				if ( isset( $warning_labels[ $warning ] ) ) {
					if ( 'customer_flag' === $warning ) {
						$flag_link = current_user_can( Capabilities::MANAGE_RESERVATIONS ) ? '#vkbm-customer-flag' : '';
						echo '<li>' . esc_html( $warning_labels[ $warning ] ) . ( $flag_link ? ' <a href="' . esc_url( $flag_link ) . '">' . esc_html__( 'Customer flag', 'vk-booking-manager' ) . '</a>' : '' ) . '</li>';
					} elseif ( 'overlap' === $warning ) {
						echo '<li>' . esc_html( $warning_labels[ $warning ] );
						foreach ( $this->find_overlapping_guest_booking_ids( $post->ID ) as $overlap_id ) {
							echo ' <a href="' . esc_url( get_edit_post_link( $overlap_id ) ) . '">' . esc_html( (string) $overlap_id ) . '</a>';
						}
						echo '</li>';
					} else {
						echo '<li>' . esc_html( $warning_labels[ $warning ] ) . '</li>';
					}
				}
			}
			echo '</ul><p>' . esc_html__( 'Review the details, then set the status to Confirmed or Cancelled and update.', 'vk-booking-manager' ) . '</p>';
			echo '<p>' . esc_html__( 'Changing the status to Cancelled will not email the customer. Contact them by email or phone if needed.', 'vk-booking-manager' ) . '</p></div>';
		}

		$is_anonymized = Booking_Anonymizer::is_anonymized( $post->ID );
		// issue #870: 個人情報を匿名化済みの予約は、上部に注記を出し、個人情報の欄を表示のみにする。
		if ( $is_anonymized ) {
			$this->render_anonymized_notice( $post->ID );
		}

		// issue #507: 予約者がメール未確認（'manual'）の場合、Google カレンダー連携の
		// notice と同じ位置・形式で注意を出す。
		$this->render_email_unconfirmed_notice( $post );

		// Google カレンダー連携（issue #476）: 未反映のときだけ、入力欄の上にお知らせを出す
		// （反映済み・未着手のときは何も出さない。司の decision record 参照）。
		if ( null !== $this->google_calendar_event_sync ) {
			$this->google_calendar_event_sync->render_booking_notice( $post->ID );
		}

		// 外部カレンダーから取り込んだ予約の注意など、予約編集画面の上部に足したいお知らせの口。
		do_action( 'vkbm_booking_meta_box_notices', $post );

		$start       = get_post_meta( $post->ID, self::META_DATE_START, true );
		$end         = get_post_meta( $post->ID, self::META_DATE_END, true );
		$resource_id = (int) get_post_meta( $post->ID, self::META_RESOURCE_ID, true );
		// #431: 予約時に指定したリソースタグ（希望タグ）。タグ未指定の予約はメタ自体が無い。
		$resource_tag_ids        = get_post_meta( $post->ID, self::META_RESOURCE_TAG_IDS, true );
		$resource_tag_ids        = is_array( $resource_tag_ids ) ? array_map( 'intval', $resource_tag_ids ) : array();
		$resource_tag_labels     = Resource_Tag_Taxonomy::get_labels_for_tag_ids( $resource_tag_ids );
		$service_id              = (int) get_post_meta( $post->ID, self::META_SERVICE_ID, true );
		$has_base_price_snapshot = metadata_exists( 'post', $post->ID, self::META_SERVICE_BASE_PRICE );
		$service_base_price      = $has_base_price_snapshot
			? (int) get_post_meta( $post->ID, self::META_SERVICE_BASE_PRICE, true )
			: ( $service_id > 0 ? max( 0, (int) get_post_meta( $service_id, '_vkbm_base_price', true ) ) : 0 );
		$customer                = (string) get_post_meta( $post->ID, self::META_CUSTOMER, true );
		$attendee_name           = (string) get_post_meta( $post->ID, self::META_ATTENDEE_NAME, true );
		$customer_tel            = (string) get_post_meta( $post->ID, self::META_CUSTOMER_TEL, true );
		$customer_mail           = (string) get_post_meta( $post->ID, self::META_CUSTOMER_MAIL, true );
		$status                  = (string) get_post_meta( $post->ID, self::META_STATUS, true );
		$note                    = (string) get_post_meta( $post->ID, self::META_NOTE, true );
		$internal_note           = (string) get_post_meta( $post->ID, self::META_INTERNAL_NOTE, true );
		$nomination_fee          = (int) get_post_meta( $post->ID, self::META_NOMINATION_FEE, true );
		// #391: サイト全体の判定からメニュー単位の判定へ置き換え。既存メニュー（新メタ未設定＝指名を使う）は
		// サイト全体の設定と等価な結果になるため、この置き換えで既存メニューの挙動は変わらない。
		// 宿泊のサイトでは新しい予約の指名料は確定時に 0 円で保存される。ここでは宿泊かどうかで 0 にせず、
		// 過去の予約が保存している指名料をそのまま表示する（#736）。
		if ( ! Staff_Editor::is_nomination_enabled_for_menu( $service_id ) ) {
			$nomination_fee = 0;
		}
		// 予約人数（複数人予約）。未設定の既存予約は1名として扱う。
		$guests        = max( 1, (int) get_post_meta( $post->ID, self::META_GUESTS, true ) );
		$guests_labels = Service_Menu_Post_Type::resolve_booking_guests_labels( $post->ID );
		// 料金区分の人数内訳スナップショット。区分定義予約は人数編集UIの代わりに内訳を表示する。
		$guest_tiers = $this->get_saved_guest_tiers( $post->ID );
		// 1ツアーあたりで規定人数を超えた分の追加料金の内訳スナップショット（超過した人がいない予約は空配列。#1003）。
		$extra_guests = Booking_Price::normalize_extra_guests( get_post_meta( $post->ID, Booking_Price::META_BOOKING_EXTRA_GUESTS, true ) );
		// 保存済みの合計（META_BASE_TOTAL_PRICE）はそのまま表示し、指名機能の現在状態で上書きしない。
		// 合計未保存の旧データのみ「単価 × 人数（＋指名料）」で再計算する（指名料は上で機能状態を反映済み）。
		$has_base_total_price = metadata_exists( 'post', $post->ID, self::META_BASE_TOTAL_PRICE );
		// 予約時点の料金の単位（1ツアーあたりの予約だけ保存されている）。合計未保存の旧データの再計算と、金額の隣の単位表記に使う。
		$booking_price_unit     = Booking_Price::normalize_unit( get_post_meta( $post->ID, Booking_Price::META_BOOKING_PRICE_UNIT, true ) );
		$base_total_price       = $has_base_total_price
			? (int) get_post_meta( $post->ID, self::META_BASE_TOTAL_PRICE, true )
			: Booking_Price::calculate_total(
				array(
					'price_unit'     => $booking_price_unit,
					'base_price'     => $service_base_price,
					'guests'         => $guests,
					'nomination_fee' => $nomination_fee,
				)
			);
		$has_billed_total_price = metadata_exists( 'post', $post->ID, self::META_BILLED_TOTAL_PRICE );
		$billed_total_price     = $has_billed_total_price ? (int) get_post_meta( $post->ID, self::META_BILLED_TOTAL_PRICE, true ) : '';
		$is_preferred           = '1' === (string) get_post_meta( $post->ID, self::META_IS_PREFERRED, true );
		$show_attendee_name     = 'disabled' !== \VKBookingManager\Common\Attendee_Name::get_mode() || '' !== trim( $attendee_name );
		$attendee_number        = Booking_Attendee_Display::get( $post->ID, $this->get_display_settings() )['number'];
		$attachment_ids         = $this->normalize_attachment_ids( get_post_meta( $post->ID, self::META_ATTACHMENTS, true ) );
		$attachment_ids_csv     = implode( ',', $attachment_ids );

		// 泊の予約は予約に保存した泊数で判定する（サイトの業種が変わっても保存した日時のまま表示する）。
		$is_stay_booking  = Lodging_Booking::is_stay_booking( $post->ID );
		$customer_address = '';
		// 未匿名化の宿泊予約だけ、保存失敗時の訂正入力を一度だけ復元する。
		if ( $is_stay_booking && ! $is_anonymized ) {
			$customer_address  = (string) get_post_meta( $post->ID, Customer_Address::BOOKING_META, true );
			$address_input_key = Customer_Address::booking_input_key( (int) $post->ID );
			$address_input     = get_transient( $address_input_key );
			if ( false !== $address_input ) {
				if ( is_string( $address_input ) ) {
					$customer_address = $address_input;
				}
				delete_transient( $address_input_key );
			}
		}

		// #828: 泊の予約は指名区分を使わないため「指名区分」の行を出さない。
		// 指名料は画面に出す金額が 0 円のときだけ「指名料」の行を出さず、合計欄の説明文も指名料に触れない文にする。
		// 行の表示と説明文の差し替えは、この1つの判定結果で決める。
		$show_nomination_category = ! $is_stay_booking;
		$show_nomination_fee_row  = ! ( $is_stay_booking && 0 === (int) $nomination_fee );
		$start_date               = $this->format_datetime_for_input( $start, 'date' );
		$start_time               = $this->format_datetime_for_input( $start, 'time' );
		$end_time                 = $this->format_datetime_for_input( $end, 'time' );

		$resources        = $this->get_resources();
		$services         = $this->get_service_menus();
		$price_hidden     = Booking_Price::is_booking_price_hidden( $post->ID );
		$base_price_label = '—';
		if ( ! $price_hidden && ( $has_base_price_snapshot || $service_id > 0 ) ) {
			$base_price_label = VKBM_Helper::format_currency( (int) $service_base_price );
		}
		$tax_label        = VKBM_Helper::get_tax_included_label();
		$base_total_label = '—';
		if ( ! $price_hidden && ( $has_base_price_snapshot || $service_id > 0 ) ) {
			$base_total_label = VKBM_Helper::format_currency( (int) $base_total_price );
		}
		$effective_billed_total_price = $has_billed_total_price ? max( 0, (int) $billed_total_price ) : max( 0, (int) $base_total_price );
		$effective_billed_total_label = '—';
		if ( ! $price_hidden && ( $has_base_price_snapshot || $service_id > 0 ) ) {
			$effective_billed_total_label = VKBM_Helper::format_currency( (int) $effective_billed_total_price );
		}
		?>
		<div class="vkbm-booking-meta">
			<table class="form-table">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reserver', 'vk-booking-manager' ); ?></th>
						<td>
							<?php $this->render_reserver_field( $post ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vkbm-booking-status"><?php esc_html_e( 'Reservation status', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input type="hidden" name="vkbm_booking[expected_status]" value="<?php echo esc_attr( (string) get_post_meta( $post->ID, self::META_STATUS, true ) ); ?>">
							<select id="vkbm-booking-status" name="vkbm_booking[status]">
								<?php foreach ( $this->get_status_options() as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							// 決済プラグインの返金欄など、予約ステータスの選択欄の直後に足したい表示の口。
							do_action( 'vkbm_booking_status_field_after', $post );
							?>
						</td>
					</tr>
					<?php if ( $is_stay_booking ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Stay', 'vk-booking-manager' ); ?></th>
						<td>
							<?php foreach ( $this->format_stay_datetime_admin( $post->ID, (string) $start, (string) $end ) as $line_index => $line ) : ?>
								<?php if ( $line_index > 0 ) : ?>
									<br><span class="vkbm-booking-estimated-check-in-time"><?php echo esc_html( $line ); ?></span>
								<?php else : ?>
									<?php echo esc_html( $line ); ?>
								<?php endif; ?>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'The check-in and check-out date and time of a stay reservation cannot be changed on this screen. To change the dates, cancel this reservation and accept a new one.', 'vk-booking-manager' ); ?></p>
						</td>
					</tr>
					<?php else : ?>
					<tr>
						<th scope="row"><label for="vkbm-booking-date"><?php esc_html_e( 'Reservation date', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input type="date" id="vkbm-booking-date" name="vkbm_booking[date]" value="<?php echo esc_attr( $start_date ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'time', 'vk-booking-manager' ); ?></th>
						<td>
							<label class="vkbm-booking-meta__time-label">
								<?php esc_html_e( 'start', 'vk-booking-manager' ); ?>
								<input type="time" name="vkbm_booking[start_time]" value="<?php echo esc_attr( $start_time ); ?>" />
							</label>
							&nbsp;
							<label class="vkbm-booking-meta__time-label">
								<?php esc_html_e( 'end', 'vk-booking-manager' ); ?>
								<input type="time" name="vkbm_booking[end_time]" value="<?php echo esc_attr( $end_time ); ?>" />
							</label>
						</td>
					</tr>
					<?php endif; ?>
					<?php $vkbm_singular = vkbm_get_base_resource_label_singular(); ?>
					<tr>
						<th scope="row">
							<?php
							/*
							 * #394: 指名の有無で見出しを出し分けていたが、人数編集の可否は料金区分の有無だけで
							 * 決まるようになったため（下記の分岐を参照）、見出しも指名の有無に関わらず統一する。
							 */
							?>
							<label for="vkbm-booking-resource">
								<?php
								printf(
									/* translators: %s: Resource label (singular). */
									esc_html__( 'Person in charge%s and number of guests', 'vk-booking-manager' ),
									esc_html( $vkbm_singular )
								);
								?>
							</label>
						</th>
						<td>
							<?php
							// 担当スタッフは単一選択。1予約は分割せず単一スタッフへ割り当てる。
							// #394 レビュー対応: 基本設定「予約枠の定員」機能OFF時はメニューの古い定員値を無視し1固定にする。
							$vkbm_max_capacity = Staff_Conflict_Detector::get_menu_capacity( $service_id );
							// 同じ時間帯に別予約があるスタッフ（保存時刻時点）を JS でプルダウンから除外するため、IDを渡す。
							// #394: 指名OFF・定員2以上のメニューでは「残数不足」も除外条件になるため、人数も渡す。
							$vkbm_conflicts          = $this->get_staff_conflict_preview( (int) $post->ID, (string) $start, (string) $end, $service_id, (int) $guests, $status );
							$vkbm_conflict_staff_ids = $vkbm_conflicts['ids'];
							// #446 安藤さんレビュー対応: 選択肢として実際に存在するリソースID一覧。競合警告の
							// 「選択肢に無い担当なら出さない」判定（is_selected_resource_conflicting）と、除外の注記の
							// 隠れ件数判定（count_hidden_resource_options）の両方で、同じ配列を使って基準を揃える。
							$vkbm_resource_option_ids = wp_list_pluck( $resources, 'ID' );

							/*
							 * #446: 選択中の担当者が、この日時では担当できない（除外一覧に含まれる）ときに出す警告の
							 * class・role・文言を、基本設定「同じスタッフの重複予約」(provider_allow_staff_overlap_admin)
							 * の設定値で決める（司の決定: https://github.com/vektor-inc/vk-booking-manager-pro/pull/448#issuecomment-5659254607）。
							 * 設定は描画時点の値を使う。保存時の動作（save_post の中断・admin_notices）は
							 * この設定値をそのまま使っており変更しない。
							 */
							$vkbm_provider_settings   = ( new Settings_Repository() )->get_settings();
							$vkbm_allow_overlap_admin = ! empty( $vkbm_provider_settings['provider_allow_staff_overlap_admin'] );
							/* translators: %1$s: 担当の呼び方。 */
							$vkbm_conflict_error_text = __( 'The selected %1$s cannot take this booking at this date and time (not enough remaining capacity, or another booking at the same time). You cannot save as is, so select another %1$s or change the date, time, or number of guests.', 'vk-booking-manager' );
							/* translators: %1$s: 担当の呼び方。 */
							$vkbm_conflict_warning_text  = $vkbm_allow_overlap_admin ? __( 'The selected %1$s cannot take this booking at this date and time (not enough remaining capacity, or another booking at the same time). You can still save because duplicate bookings are allowed in the settings.', 'vk-booking-manager' ) : __( 'This %1$s has other reservations for the same time slot.', 'vk-booking-manager' );
							$vkbm_is_warning             = in_array( $resource_id, $vkbm_conflicts['warning_ids'], true );
							$vkbm_conflict_warning_class = 'vkbm-alert vkbm-alert--compact ' . ( $vkbm_is_warning ? 'vkbm-alert__warning' : 'vkbm-alert__danger' );
							$vkbm_conflict_warning_role  = $vkbm_is_warning ? 'status' : 'alert';
							$vkbm_conflict_text          = $vkbm_is_warning ? $vkbm_conflict_warning_text : $vkbm_conflict_error_text;
							if ( in_array( $resource_id, $vkbm_conflicts['buffer_ids'], true ) ) {
								$vkbm_conflict_text .= ' ' . Staff_Conflict_Detector::get_buffer_check_message();
							}
							// #446 安藤さんレビュー対応: 選択中の担当者そのものが、この日時では担当できない
							// （除外一覧に含まれる）状態かどうか。次のいずれかに該当する場合は判定対象外とする:
							// 未選択（0）／選択肢に存在しない担当（削除・非公開等）／キャンセル・無断キャンセル
							// （is_staff_check_target_status() が false を返すステータス。save_post() の保存時
							// チェックと同じ基準で、キャンセル・無断キャンセルは枠を消費しないため対象外）。
							// プルダウン直下に出す vkbm-booking-resource-conflict-warning の表示・非表示に使う。
							$vkbm_show_conflict_warning = self::is_staff_check_target_status( $status )
								&& self::is_selected_resource_conflicting( $resource_id, $vkbm_conflict_staff_ids, $vkbm_resource_option_ids );
							// #446: 除外一覧のうち、実際にプルダウンから隠される（選択肢として存在し、かつ選択中でない）
							// スタッフが1件以上いるかどうかで、注記（vkbm-booking-resource-description）の
							// 表示・非表示を決める。選択中のスタッフは除外一覧に含まれていても常に表示されるため、
							// 除外一覧の件数そのものではなく、実際に隠れる件数で判定する。安藤さんレビュー対応:
							// こちらはステータスによる出し分けをしない（除外の注記・選択肢の隠し方は今回の対応
							// より前と同じ挙動のまま。警告（vkbm-booking-resource-conflict-warning）だけが対象）。
							$vkbm_hidden_resource_option_count = self::count_hidden_resource_options(
								$vkbm_conflict_staff_ids,
								$vkbm_resource_option_ids,
								$resource_id
							);
							$vkbm_show_resource_notice         = $vkbm_hidden_resource_option_count > 0;
							// #446 安藤さんレビュー対応: 希望タグ警告（vkbm-booking-resource-tag-warning）は、
							// 希望タグの有無に関わらず描画時点では常に hidden（担当変更後の判定結果を JS が
							// その都度反映する警告のため、初期状態は必ず非表示）。そのため PHP 側では
							// aria-describedby へ常に含めてはならない（含めると、非表示の要素を常時参照する
							// ことになり、#431 が避けたかった状態に逆戻りする）。表示状態が変わるたびに
							// JS（updateResourceTagWarning）が setResourceDescribedBy() で自分の ID を
							// 足し引きする。選択中担当者の競合警告（vkbm-booking-resource-conflict-warning）と
							// 除外の注記（vkbm-booking-resource-description）は、初期描画時点で表示状態が
							// 確定しているため、ここで含める。並び順は「競合警告 → 除外の注記」で固定する
							// （JS 側の RESOURCE_DESCRIBED_BY_ORDER と同じ順序）。
							$vkbm_resource_described_by = array();
							if ( $vkbm_show_conflict_warning ) {
								$vkbm_resource_described_by[] = 'vkbm-booking-resource-conflict-warning';
							}
							if ( $vkbm_show_resource_notice ) {
								$vkbm_resource_described_by[] = 'vkbm-booking-resource-description';
							}
							?>
							<select id="vkbm-booking-resource" class="vkbm-booking-resource" name="vkbm_booking[resource_id]" data-conflict-staff-ids="<?php echo esc_attr( implode( ',', $vkbm_conflict_staff_ids ) ); ?>" data-warning-staff-ids="<?php echo esc_attr( implode( ',', $vkbm_conflicts['warning_ids'] ) ); ?>" data-buffer-staff-ids="<?php echo esc_attr( implode( ',', $vkbm_conflicts['buffer_ids'] ) ); ?>" data-required-tag-ids="<?php echo esc_attr( implode( ',', $resource_tag_ids ) ); ?>"
							<?php
							if ( ! empty( $vkbm_resource_described_by ) ) :
								?>
								aria-describedby="<?php echo esc_attr( implode( ' ', $vkbm_resource_described_by ) ); ?>"<?php endif; ?>>
								<option value="0">
									<?php
									printf(
										/* translators: %s: Resource label (singular). */
										esc_html__( 'Select %s', 'vk-booking-manager' ),
										esc_html( $vkbm_singular )
									);
									?>
								</option>
								<?php foreach ( $resources as $resource ) : ?>
									<?php // #431: 担当変更時のタグ照合用に、リソースごとの保有タグ ID を data 属性で渡す。 ?>
									<option value="<?php echo esc_attr( (string) $resource->ID ); ?>" data-tag-ids="<?php echo esc_attr( implode( ',', Resource_Tag_Taxonomy::get_tag_ids( (int) $resource->ID ) ) ); ?>" <?php selected( $resource_id, $resource->ID ); ?>>
										<?php echo esc_html( vkbm_get_resource_display_name( (int) $resource->ID ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php // #446 安藤さんレビュー対応: 設定ON/OFFで class・role・文言を変数化し、<p> は1つにまとめる（要素は常に出力し hidden 属性で出し分け。ノードの出し入れはしない）。 ?>
							<p id="vkbm-booking-resource-conflict-warning" data-error-text="<?php echo esc_attr( sprintf( $vkbm_conflict_error_text, $vkbm_singular ) ); ?>" data-warning-text="<?php echo esc_attr( sprintf( $vkbm_conflict_warning_text, $vkbm_singular ) ); ?>" data-buffer-text="<?php echo esc_attr( Staff_Conflict_Detector::get_buffer_check_message() ); ?>" class="<?php echo esc_attr( $vkbm_conflict_warning_class ); ?>" role="<?php echo esc_attr( $vkbm_conflict_warning_role ); ?>"<?php echo $vkbm_show_conflict_warning ? '' : ' hidden'; ?>>
								<?php
								printf(
									esc_html( $vkbm_conflict_text ),
									esc_html( $vkbm_singular )
								);
								?>
							</p>
							<?php // #446: 除外という動作が起きていることを伝える注記。エラー・警告ではなく情報のため vkbm-alert__info を使う（除外0件では hidden）。 ?>
							<p class="vkbm-alert vkbm-alert__info vkbm-alert--compact" id="vkbm-booking-resource-description" role="status"<?php echo $vkbm_show_resource_notice ? '' : ' hidden'; ?>>
								<?php
								// #394 レビュー対応（項目3）: 除外理由が「同一メニュー内の残数不足」と
								// 「別メニューでの重複」の2種類に増えたため、プルダウンの表示・非表示だけでは
								// 管理者の直感に反するケースが起き得る（同じメニューなら相乗りできるのに、
								// 別メニューの予約が理由で消えている等）。個別の選択肢に理由を出す新しい
								// 見せ方までは踏み込まず、説明文を1つ添えるにとどめる。
								// #446: 「表示されません」は選択肢が欠けているように読めるため、「除外されています」の
								// 意味へ見直す。あわせて、隠れている選択肢が0件のときはこの注記自体を hidden にする。
								printf(
									/* translators: %s: Resource label (singular), e.g. "staff". */
									esc_html(
										vkbm_get_admin_menu_label_text(
											/* translators: %s: リソースの呼び方または入力項目名。 */
											__( 'Any %s who cannot take this booking (not enough remaining capacity for this menu, or already booked for another menu at this time) are excluded from the options.', 'vk-booking-manager' ),
											/* translators: %1$s: メニューの呼び方、%2$s: 項目名またはリソースの呼び方。 */
											__( 'Any %2$s who cannot take this booking (not enough remaining capacity for this %1$s, or already booked for another %1$s at this time) are excluded from the options.', 'vk-booking-manager' ),
											array( '%1$s' ),
											false,
											// 外側の printf が呼び方の % を書式として解釈しないようにする。
											str_replace( '%', '%%', vkbm_get_custom_base_menu_label() )
										)
									),
									esc_html( $vkbm_singular )
								);
								?>
							</p>
							<?php if ( ! empty( $resource_tag_labels ) ) : ?>
								<?php // #431: 予約時にユーザーが指定したリソースタグ（希望タグ）を表示する。 ?>
								<p class="description vkbm-booking-resource-tag">
									<?php
									printf(
										/* translators: %s: Comma-separated resource tag names requested by the customer. */
										esc_html__( 'Requested tag: %s', 'vk-booking-manager' ),
										esc_html( implode( ', ', $resource_tag_labels ) )
									);
									?>
								</p>
								<?php // #431: 担当変更時、変更先のリソースが希望タグを持っていない場合に JS で表示する警告（保存自体はブロックしない）。 ?>
								<p id="vkbm-booking-resource-tag-warning" class="vkbm-alert vkbm-alert__warning vkbm-alert--compact" role="status" hidden>
									<?php
									printf(
										/* translators: %s: Resource label (singular), e.g. "staff". */
										esc_html__( 'The selected %s does not have the requested resource tag.', 'vk-booking-manager' ),
										esc_html( $vkbm_singular )
									);
									?>
								</p>
							<?php endif; ?>
							<?php
							/*
							 * #394: 指名を使うメニューでも複数人まで予約できるようになったため、人数編集の可否は
							 * 「指名の有無」では判断しない。「料金区分（$guest_tiers）が定義済みかどうか」（後述の
							 * とおり、定員機能OFFによる人数ロックも同様に扱う）で判断する。料金区分が定義済みの
							 * 予約は、指名の有無に関わらず区分ごとの内訳表示のみ（編集不可）。
							 *
							 * #394 レビュー対応（項目1）: 予約枠の定員機能がOFF（$vkbm_max_capacity === 1）で、
							 * かつ保存済みの人数が2以上の予約も、料金区分ありと同じ「表示のみ・保存済み値を
							 * 保持」に倒す。この条件を外すと <input max="1" value="3"> のような不整合な入力欄が
							 * 描画され、ブラウザのネイティブ制約検証で保存自体がブロックされてしまう
							 * （機能OFFは人数編集対象外として扱う。save_post() の $guests_locked_by_capacity と対称）。
							 */
							$vkbm_guests_locked = ! empty( $guest_tiers ) || ( 1 === $vkbm_max_capacity && (int) $guests > 1 ) || $is_stay_booking;
							?>
							<?php if ( $vkbm_guests_locked ) : ?>
								<?php $vkbm_guests_unit = $guests_labels['guests_unit_label']; ?>
								<p class="vkbm-booking-guests">
									<?php echo esc_html( $guests_labels['guests_count_label'] ); ?>
									<span class="vkbm-booking-meta__value"><?php echo esc_html( vkbm_format_guests_count( (int) $guests, $vkbm_guests_unit ) ); ?></span>
								</p>
								<?php if ( ! empty( $guest_tiers ) ) : ?>
									<?php // 料金区分が定義されている予約は、人数編集の代わりに区分ごとの内訳を表示する（編集不可）。 ?>
									<ul class="vkbm-booking-guest-tiers">
										<?php foreach ( $guest_tiers as $tier ) : ?>
											<li>
												<?php
												printf(
													/* translators: 1: Price category label, 2: Quantity value (with unit). */
													esc_html__( '%1$s: %2$s', 'vk-booking-manager' ),
													esc_html( (string) $tier['label'] ),
													esc_html( vkbm_format_guests_count( (int) $tier['count'], $vkbm_guests_unit ) )
												);
												?>
											</li>
										<?php endforeach; ?>
									</ul>
									<p class="description">
										<?php esc_html_e( 'This booking uses price categories. The breakdown is fixed at the time of reservation.', 'vk-booking-manager' ); ?>
									</p>
								<?php else : ?>
									<?php
									// #394 レビュー対応（再々レビュー・項目3）: 定員機能OFFでロックされたケース
									// （料金区分なし）は「人数: N名」とだけ表示され、なぜ編集できないのかが
									// 伝わらないまま残っていた（料金区分ケースの説明文との非対称）。理由を
									// 状態説明だけで伝える（設定画面への行動喚起にはしない。行動喚起にする
									// なら遷移導線もセットで用意する必要があり、料金区分ケースの説明文と
									// 対称性が崩れるため。植草の判断）。
									?>
									<p class="description">
										<?php esc_html_e( "This booking's number of guests cannot be edited because the slot capacity feature is currently disabled.", 'vk-booking-manager' ); ?>
									</p>
								<?php endif; ?>
							<?php else : ?>
								<?php
								// 人数入力欄と直下の説明文を aria-describedby で紐付ける（既存パターン踏襲: class-service-menu-editor.php）。
								$vkbm_guests_description_id = 'vkbm-booking-guests-description';
								?>
								<p class="vkbm-booking-guests">
									<label>
										<?php echo esc_html( $guests_labels['guests_count_label'] ); ?>
										<input type="number" class="small-text" name="vkbm_booking[guests]" min="1" max="<?php echo esc_attr( (string) $vkbm_max_capacity ); ?>" step="1" value="<?php echo esc_attr( (string) max( 1, (int) $guests ) ); ?>" aria-describedby="<?php echo esc_attr( $vkbm_guests_description_id ); ?>" />
									</label>
								</p>
								<p class="description" id="<?php echo esc_attr( $vkbm_guests_description_id ); ?>">
									<?php
									printf(
										/* translators: %d: Maximum number of guests per booking. */
										esc_html__( 'Up to %d guests can be reserved per booking. The base fee is recalculated from the number of guests on save.', 'vk-booking-manager' ),
										(int) $vkbm_max_capacity
									);
									?>
									<?php if ( Staff_Editor::is_nomination_enabled_for_menu( $service_id ) ) : ?>
										<br />
										<?php
										printf(
											Industry_Presets::supports( 'lodging' )
												? /* translators: %1$s: Resource label (singular), e.g. "room". */
												esc_html(
													vkbm_get_admin_menu_label_text(
														/* translators: %s: リソースの呼び方または入力項目名。 */
														__( 'Because this menu allows %1$s selection, the selected %1$s will be assigned to this entire group, making the time slot exclusive to this booking.', 'vk-booking-manager' ),
														/* translators: %1$s: メニューの呼び方、%2$s: 項目名またはリソースの呼び方。 */
														__( 'Because this %1$s allows %2$s selection, the selected %2$s will be assigned to this entire group, making the time slot exclusive to this booking.', 'vk-booking-manager' ),
														array( '%1$s' ),
														false,
														// 外側の printf が呼び方の % を書式として解釈しないようにする。
														str_replace( '%', '%%', vkbm_get_custom_base_menu_label() )
													)
												)
												: /* translators: %s: Resource label (singular), e.g. "staff". */
												esc_html(
													vkbm_get_admin_menu_label_text(
														/* translators: %s: リソースの呼び方または入力項目名。 */
														__( 'Because this menu uses nomination, the nominated %s will take charge of this entire group, making the time slot exclusive to this booking.', 'vk-booking-manager' ),
														/* translators: %1$s: メニューの呼び方、%2$s: 項目名またはリソースの呼び方。 */
														__( 'Because this %1$s uses nomination, the nominated %2$s will take charge of this entire group, making the time slot exclusive to this booking.', 'vk-booking-manager' ),
														array( '%1$s' ),
														false,
														// 外側の printf が呼び方の % を書式として解釈しないようにする。
														str_replace( '%', '%%', vkbm_get_custom_base_menu_label() )
													)
												),
											esc_html( $vkbm_singular )
										);
										?>
									<?php endif; ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $show_nomination_category ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( Industry_Presets::supports( 'lodging' ) ? __( 'Selection category', 'vk-booking-manager' ) : __( 'Nomination category', 'vk-booking-manager' ) ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="vkbm_booking[is_staff_preferred]" value="1" <?php checked( $is_preferred ); ?> />
								<?php
								$singular = vkbm_get_base_resource_label_singular();
								printf(
									/* translators: %s: Resource label (singular). */
									Industry_Presets::supports( 'lodging' ) ? esc_html__( 'Reservation with %s selected by customer', 'vk-booking-manager' ) : esc_html__( 'Reservation of %s nomination by customer', 'vk-booking-manager' ),
									esc_html( $singular )
								);
								?>
							</label>
							<p class="description">
								<?php
								$singular = vkbm_get_base_resource_label_singular();
								printf(
									/* translators: %s: Resource label (singular). */
									Industry_Presets::supports( 'lodging' ) ? esc_html__( 'Checked when a customer makes a reservation by selecting %s.', 'vk-booking-manager' ) : esc_html__( 'Checked when a customer makes a reservation by naming %s.', 'vk-booking-manager' ),
									esc_html( $singular )
								);
								?>
								<br />
								<?php
								printf(
									/* translators: %s: nomination fee label */
									esc_html__( 'Prices are based on the "basic service fee", "%s", and "total basic fee" saved at the time of reservation. Please enter the "total billing amount" if necessary.', 'vk-booking-manager' ),
									esc_html( vkbm_get_nomination_fee_label() )
								);
								?>
							</p>
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( $show_nomination_fee_row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( vkbm_get_nomination_fee_label() ); ?></th>
						<td>
							<span class="vkbm-booking-meta__value">
								<?php
								echo esc_html( $price_hidden ? '—' : VKBM_Helper::format_currency( (int) $nomination_fee ) );
								?>
							</span>
							<?php
							if ( ! $price_hidden && '' !== $tax_label ) {
								echo ' ' . esc_html( $tax_label );
							}
							?>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="vkbm-booking-service">
						<?php
						echo esc_html(
							vkbm_get_admin_menu_label_text(
								__( 'Menu', 'vk-booking-manager' ),
								'%1$s'
							)
						);
						?>
						</label></th>
						<td>
							<input type="hidden" name="vkbm_booking[service_id]" value="<?php echo esc_attr( (string) $service_id ); ?>" />
							<label class="vkbm-booking-service-change-toggle">
								<input type="checkbox" id="vkbm-booking-allow-service-change" name="vkbm_booking[allow_service_change]" value="1" />
								<?php
								echo esc_html(
									vkbm_get_admin_menu_label_text(
										__( 'Change menu (exception)', 'vk-booking-manager' ),
										/* translators: %1$s: 設定したメニューの呼び方。 */
										__( 'Change %1$s (exception)', 'vk-booking-manager' )
									)
								);
								?>
							</label>
							<select id="vkbm-booking-service" name="vkbm_booking[service_id_select]" disabled>
								<option value="0">
								<?php
								echo esc_html(
									vkbm_get_admin_menu_label_text(
										__( 'Select menu', 'vk-booking-manager' ),
										/* translators: %1$s: 設定したメニューの呼び方。 */
										__( 'Select %1$s', 'vk-booking-manager' )
									)
								);
								?>
								</option>
								<?php foreach ( $services as $service ) : ?>
									<option value="<?php echo esc_attr( (string) $service->ID ); ?>" <?php selected( $service_id, $service->ID ); ?>>
										<?php echo esc_html( get_the_title( $service ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php
								echo esc_html(
									vkbm_get_admin_menu_label_text(
										__( 'In principle, the menu selected at the time of reservation will not be changed. Please check and select only if you need to make changes (the price saved at the time of booking will not be changed).', 'vk-booking-manager' ),
										/* translators: %1$s: 設定したメニューの呼び方。 */
										Nomination_Min_Guests_Message::join_sentences( __( 'In principle, the %1$s selected at the time of reservation will not be changed.', 'vk-booking-manager' ), __( 'Please check and select only if you need to make changes (the price saved at the time of booking will not be changed).', 'vk-booking-manager' ) )
									)
								);
								?>
							</p>
						</td>
					</tr>
					<?php if ( $price_hidden || empty( $guest_tiers ) || Booking_Price::is_per_booking( $booking_price_unit ) ) : ?>
						<?php // 料金区分メニューでは区分ごとの小計が別途表示され、この「サービス基本料金」行は常に0円で冗長になるため非表示にする（区分なしの単一料金メニューのときのみ出力する / #338）。1ツアーあたりは区分が追加料金の単価でツアー料金は基本料金のため、区分があっても出力する（#1003）。 ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Service basic fee', 'vk-booking-manager' ); ?></th>
							<td>
								<?php // 1ツアーあたりの予約は、基本料金が人数を掛けない金額だと分かるよう単位を添え、金額と単位を折り返さない塊にする。 ?>
								<span class="vkbm-booking-meta__value">
									<?php
									if ( ! $price_hidden && Booking_Price::is_per_booking( $booking_price_unit ) && ( $has_base_price_snapshot || $service_id > 0 ) ) {
										echo wp_kses_post( Booking_Price_Display::format_price_with_unit_html( (int) $service_base_price ) );
									} else {
										echo esc_html( $base_price_label );
									}
									?>
								</span>
								<?php
								if ( ! $price_hidden && '' !== $tax_label ) {
									echo ' ' . esc_html( $tax_label );
								}
								?>
								<p class="description">
									<?php esc_html_e( 'This is the basic service charge at the time of reservation. (Cannot be edited)', 'vk-booking-manager' ); ?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
					<?php if ( array() !== $extra_guests ) : ?>
						<?php // 1ツアーあたりで基本料金に含まれる人数を超えた分の追加料金は、ツアー料金とは別に、区分ごとの超過人数と合わせて出す（#1003）。 ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Extra guest fee', 'vk-booking-manager' ); ?></th>
							<td>
								<ul class="vkbm-booking-extra-guests">
									<?php foreach ( $extra_guests['tiers'] as $extra_tier ) : ?>
										<li><?php echo esc_html( $price_hidden ? (string) $extra_tier['label'] . ' × ' . vkbm_format_guests_count( (int) $extra_tier['count'], $guests_labels['guests_unit_label'] ) : Booking_Price_Display::format_extra_guest_tier_text( $extra_tier, $guests_labels['guests_unit_label'] ) ); ?></li>
									<?php endforeach; ?>
								</ul>
								<span class="vkbm-booking-meta__value"><?php echo esc_html( $price_hidden ? '—' : VKBM_Helper::format_currency( Price_Tiers::total_price( $extra_guests['tiers'] ) ) ); ?></span>
								<?php
								if ( ! $price_hidden && '' !== $tax_label ) {
									echo ' ' . esc_html( $tax_label );
								}
								?>
								<p class="description">
									<?php
									printf(
										/* translators: %d: number of guests included in the basic price. */
										esc_html__( 'This is the fee for the guests over the %d included in the basic price. (Cannot be edited)', 'vk-booking-manager' ),
										(int) $extra_guests['included_guests']
									);
									?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Total basic fee', 'vk-booking-manager' ); ?></th>
						<td>
							<span class="vkbm-booking-meta__value"><?php echo esc_html( $base_total_label ); ?></span>
							<?php if ( $price_hidden ) : ?>
								<p class="description">
								<?php
								echo esc_html(
									vkbm_get_admin_menu_label_text(
										__( 'Prices are not shown to customers for this menu.', 'vk-booking-manager' ),
										/* translators: %1$s: 設定したメニューの呼び方。 */
										__( 'Prices are not shown to customers for this %1$s.', 'vk-booking-manager' )
									)
								);
								?>
								</p>
							<?php endif; ?>
							<?php
							if ( ! $price_hidden && '' !== $tax_label ) {
								echo ' ' . esc_html( $tax_label );
							}
							?>
							<p class="description">
								<?php
								if ( $show_nomination_fee_row ) {
									printf(
										/* translators: %s: nomination fee label */
										esc_html__( 'This is the total of the basic service fee + %s at the time of reservation. (Cannot be edited)', 'vk-booking-manager' ),
										esc_html( vkbm_get_nomination_fee_label() )
									);
								} else {
									esc_html_e( 'This is the total fee at the time of reservation. (Cannot be edited)', 'vk-booking-manager' );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vkbm-booking-billed-total-price"><?php esc_html_e( 'Total billing amount', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input
								type="number"
								id="vkbm-booking-billed-total-price"
								name="vkbm_booking[billed_total_price]"
								class="small-text vkbm-price-input"
								min="0"
								step="1"
								value="<?php echo esc_attr( '' === $billed_total_price ? '' : (string) max( 0, (int) $billed_total_price ) ); ?>"
								placeholder="<?php echo esc_attr( $price_hidden ? '' : (string) max( 0, (int) $base_total_price ) ); ?>"
							/>
							<?php
							if ( '' !== $tax_label ) {
								echo ' ' . esc_html( $tax_label );
							}
							?>
							<?php if ( ! $price_hidden ) : ?>
							<p class="description">
								<?php
								if ( $show_nomination_fee_row ) {
									printf(
										/* translators: %s: nomination fee label */
										esc_html__( 'If there are any service changes or additional charges, please enter the final amount charged, including the %s. If not entered, the total basic fee will be applied.', 'vk-booking-manager' ),
										esc_html( vkbm_get_nomination_fee_label() )
									);
								} else {
									esc_html_e( 'If there are any service changes or additional charges, please enter the final amount charged. If not entered, the total basic fee will be applied.', 'vk-booking-manager' );
								}
								?>
							</p>
							<?php endif; ?>
							<?php if ( ! $price_hidden ) : ?>
							<p class="description">
								<?php
								printf(
									/* translators: %s: price amount */
									esc_html__( 'Current applicable amount (reference): %s', 'vk-booking-manager' ),
									esc_html( $effective_billed_total_label )
								);
								?>
							</p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $show_attendee_name ) : ?>
						<?php if ( $is_anonymized ) : ?>
							<?php $this->render_readonly_row( \VKBookingManager\Common\Attendee_Name::get_label(), $attendee_name ); ?>
						<?php else : ?>
						<tr>
							<th scope="row"><label for="vkbm-booking-attendee-name"><?php echo esc_html( \VKBookingManager\Common\Attendee_Name::get_label() ); ?></label></th>
							<td><input type="text" id="vkbm-booking-attendee-name" name="vkbm_booking[attendee_name]" value="<?php echo esc_attr( $attendee_name ); ?>" maxlength="<?php echo esc_attr( (string) \VKBookingManager\Common\Attendee_Name::MAX_LENGTH ); ?>" /></td>
						</tr>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( ! $is_anonymized && '' !== $attendee_number ) : ?>
						<?php $this->render_readonly_row( Booking_Attendee_Resolver::get_number_label( $this->get_display_settings() ), $attendee_number ); ?>
					<?php endif; ?>
					<?php if ( $is_anonymized ) : ?>
						<?php $this->render_readonly_row( __( 'customer name', 'vk-booking-manager' ), $customer ); ?>
						<?php $this->render_readonly_row( __( 'telephone number', 'vk-booking-manager' ), $customer_tel ); ?>
						<?php $this->render_readonly_row( __( 'email address', 'vk-booking-manager' ), $customer_mail ); ?>
					<?php else : ?>
					<tr>
						<th scope="row"><label for="vkbm-booking-customer"><?php esc_html_e( 'customer name', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input type="text" id="vkbm-booking-customer" name="vkbm_booking[customer]" value="<?php echo esc_attr( $customer ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vkbm-booking-tel"><?php esc_html_e( 'telephone number', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input type="tel" id="vkbm-booking-tel" name="vkbm_booking[customer_tel]" value="<?php echo esc_attr( $customer_tel ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vkbm-booking-email"><?php esc_html_e( 'email address', 'vk-booking-manager' ); ?></label></th>
						<td>
							<input type="email" id="vkbm-booking-email" name="vkbm_booking[customer_email]" value="<?php echo esc_attr( $customer_mail ); ?>" />
						</td>
					</tr>
					<?php endif; ?>
					<?php if ( $is_stay_booking ) : ?>
						<?php if ( $is_anonymized ) : ?>
							<?php $this->render_readonly_row( __( 'Address', 'vk-booking-manager' ), '' ); ?>
						<?php else : ?>
						<tr>
							<th scope="row"><label for="vkbm-booking-address"><?php esc_html_e( 'Address (optional)', 'vk-booking-manager' ); ?></label></th>
							<td>
								<input type="text" class="regular-text" id="vkbm-booking-address" name="vkbm_booking[customer_address_full]" value="<?php echo esc_attr( $customer_address ); ?>" aria-describedby="vkbm-booking-address-help" />
								<p class="description" id="vkbm-booking-address-help"><?php esc_html_e( 'Please enter the address at the time of booking in 255 characters or fewer.', 'vk-booking-manager' ); ?></p>
							</td>
						</tr>
						<?php endif; ?>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="vkbm-booking-attachments"><?php esc_html_e( 'History image', 'vk-booking-manager' ); ?></label></th>
						<td>
							<div class="vkbm-booking-attachments">
								<ul class="vkbm-booking-attachments__list" data-remove-label="<?php esc_attr_e( 'delete', 'vk-booking-manager' ); ?>">
									<?php foreach ( $attachment_ids as $attachment_id ) : ?>
										<li class="vkbm-booking-attachments__item" data-id="<?php echo esc_attr( (string) $attachment_id ); ?>">
											<?php
											echo wp_get_attachment_image(
												$attachment_id,
												'thumbnail',
												false,
												array(
													'class' => 'vkbm-booking-attachments__image',
													'data-full-url' => wp_get_attachment_image_url( $attachment_id, 'full' ) ? wp_get_attachment_image_url( $attachment_id, 'full' ) : '',
												)
											);
											?>
											<button type="button" class="vkbm-button vkbm-button__xs vkbm-button-outline vkbm-button-outline__danger vkbm-booking-attachments__remove">
												<?php esc_html_e( 'delete', 'vk-booking-manager' ); ?>
											</button>
										</li>
									<?php endforeach; ?>
								</ul>
								<div class="vkbm-booking-attachments__lightbox" hidden>
									<div class="vkbm-booking-attachments__lightbox-backdrop" data-lightbox-close="1"></div>
									<div class="vkbm-booking-attachments__lightbox-content" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'enlarge image', 'vk-booking-manager' ); ?>">
										<img class="vkbm-booking-attachments__lightbox-image" alt="" />
										<div class="vkbm-booking-attachments__lightbox-actions">
											<button type="button" class="vkbm-button vkbm-button__sm vkbm-button-outline vkbm-button-outline__secondary vkbm-booking-attachments__lightbox-prev" data-lightbox-prev="1">
												<?php esc_html_e( 'Previous', 'vk-booking-manager' ); ?>
											</button>
											<button type="button" class="vkbm-button vkbm-button__sm vkbm-button-outline vkbm-button-outline__secondary vkbm-booking-attachments__lightbox-next" data-lightbox-next="1">
												<?php esc_html_e( 'to the next', 'vk-booking-manager' ); ?>
											</button>
											<button type="button" class="vkbm-button vkbm-button__sm vkbm-button__secondary vkbm-booking-attachments__lightbox-close" data-lightbox-close="1">
												<?php esc_html_e( 'close', 'vk-booking-manager' ); ?>
											</button>
										</div>
									</div>
								</div>
								<input type="hidden" id="vkbm-booking-attachments" name="vkbm_booking[attachment_ids]" value="<?php echo esc_attr( $attachment_ids_csv ); ?>" />
								<button type="button" class="button vkbm-booking-attachments__add">
									<?php esc_html_e( 'addition', 'vk-booking-manager' ); ?>
								</button>
								<p class="description"><?php esc_html_e( 'You can register multiple images.', 'vk-booking-manager' ); ?><br /><?php esc_html_e( 'Images uploaded from here will be automatically converted and resized to jpg format.', 'vk-booking-manager' ); ?></p>
							</div>
						</td>
					</tr>
					<?php $this->render_custom_field_rows( $post->ID, $is_anonymized ); ?>
					<?php if ( $is_anonymized ) : ?>
						<?php $this->render_readonly_row( __( 'memo', 'vk-booking-manager' ), $note ); ?>
						<?php $this->render_readonly_row( __( 'Management memo', 'vk-booking-manager' ), $internal_note ); ?>
					<?php else : ?>
					<tr>
						<th scope="row"><label for="vkbm-booking-note"><?php esc_html_e( 'memo', 'vk-booking-manager' ); ?></label></th>
						<td>
							<textarea id="vkbm-booking-note" name="vkbm_booking[note]" rows="4" class="large-text"><?php echo esc_textarea( $note ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="vkbm-booking-internal-note"><?php esc_html_e( 'Management memo', 'vk-booking-manager' ); ?></label></th>
						<td>
							<textarea id="vkbm-booking-internal-note" name="vkbm_booking[internal_note]" rows="3" class="large-text"><?php echo esc_textarea( $internal_note ); ?></textarea>
						</td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Save booking meta.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_post( int $post_id, WP_Post $post ): void {
		// #477 再入ガード: このメソッドの中で wp_update_post() を呼ぶと
		// save_post_{$post_type} フックが再発火し、このメソッド自身が入れ子で
		// 呼び直される。入れ子側の実行をここで止めないと、変更前ステータスの
		// 読み取りタイミングがずれて通知メールの送信入口が二重に呼ばれてしまう。
		// 同じ投稿IDの再入だけを止めればよいため、投稿IDをキーにして判定する
		// （#477 レビュー対応: 単一の bool だと別の投稿IDの保存まで巻き込んで
		// 黙って落ちてしまうため）。
		if ( isset( $this->saving_post_ids[ $post_id ] ) ) {
			return;
		}

		$this->saving_post_ids[ $post_id ] = true;

		try {
			$this->save_post_inner( $post_id, $post );
		} finally {
			unset( $this->saving_post_ids[ $post_id ] );
		}
	}

	/**
	 * 編集画面の入力日時をサイト時刻で厳密に読み取る。
	 *
	 * @param string $value 日時文字列。
	 * @return DateTimeImmutable|null 有効な日時。欠損・不正なら null。
	 */
	private function parse_occupancy_datetime( string $value ): ?DateTimeImmutable {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/D', $value ) ) {
			return null;
		}
		$value  = str_replace( 'T', ' ', $value );
		$date   = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', 16 === strlen( $value ) ? $value . ':00' : $value, wp_timezone() );
		$errors = DateTimeImmutable::getLastErrors();
		return false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ? $date : null;
	}

	/**
	 * 予約編集で保存する日時・占有終了と、日時・新規の判定を決める。
	 *
	 * @param int    $post_id    予約ID。
	 * @param string $start      入力した開始。
	 * @param string $end        入力したサービス終了。
	 * @param int    $service_id 入力したメニューID。
	 * @return array{start: string, end: string, total_end: string, time_changed: bool, is_new: bool} 保存する日時と変更判定。
	 */
	private function resolve_occupancy( int $post_id, string $start, string $end, int $service_id ): array {
		$raw_start    = (string) get_post_meta( $post_id, self::META_DATE_START, true );
		$raw_end      = (string) get_post_meta( $post_id, self::META_DATE_END, true );
		$raw_total    = (string) get_post_meta( $post_id, self::META_TOTAL_END, true );
		$saved_start  = $this->parse_occupancy_datetime( $raw_start );
		$saved_end    = $this->parse_occupancy_datetime( $raw_end );
		$saved_total  = $this->parse_occupancy_datetime( $raw_total );
		$input_start  = $this->parse_occupancy_datetime( $start );
		$input_end    = $this->parse_occupancy_datetime( $end );
		$minute       = static fn( ?DateTimeImmutable $date ): string => $date ? $date->format( 'Y-m-d H:i' ) : '';
		$same_inputs  = $minute( $saved_start ) === $minute( $input_start ) && $minute( $saved_end ) === $minute( $input_end );
		$is_readable  = $input_start && $input_end;
		$time_changed = ! ( $is_readable && $same_inputs );
		$is_new       = 'auto-draft' === get_post_status( $post_id ) || ! metadata_exists( 'post', $post_id, self::META_STATUS );
		$result       = array(
			'start'        => $start,
			'end'          => $end,
			'total_end'    => $raw_total,
			'time_changed' => $time_changed,
			'is_new'       => $is_new,
		);
		if ( ! $is_new && ! $time_changed ) {
			// 入力欄が落とす秒を保存済みの日時から削らず、次の日時変更でも同じ差を移せるようにする。
			$result['start'] = $raw_start;
			$result['end']   = $raw_end;
			$input_start     = $saved_start;
			$input_end       = $saved_end;
		}
		if ( Lodging_Booking::is_stay_booking( $post_id ) ) {
			return $result;
		}

		$menu_changed = (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) !== $service_id;
		if ( ! $is_new && ! $menu_changed && $same_inputs ) {
			// 欠損・不正な終了を現在の設定で補修しない。有効な負の差だけサービス終了で止める。
			if ( $saved_total && $saved_end && $saved_total < $saved_end ) {
				$result['total_end'] = $raw_end;
			}
			return $result;
		}
		if ( ! $is_readable ) {
			// 日時の欄を空にした保存で、変更前の占有終了を残して無関係な時間をふさがない。
			$result['total_end'] = $end;
			return $result;
		}
		if ( ! $is_new && ! $menu_changed && $saved_end && $saved_total && $saved_total > $saved_end ) {
			$buffer_seconds      = $saved_total->getTimestamp() - $saved_end->getTimestamp();
			$result['total_end'] = $input_end->setTimestamp( $input_end->getTimestamp() + $buffer_seconds )->format( 'Y-m-d H:i:s' );
			return $result;
		}

		// 予約ページと同じ設定解決を使い、手入力したサービス終了へ実効バッファを加える。
		$availability = new \VKBookingManager\Availability\Availability_Service();
		// get_post( 0 ) は編集中の予約を返すため、メニュー未選択は 0 分として扱い、AJAX の判定と揃える。
		$menu                = $service_id > 0 ? get_post( $service_id ) : null;
		$settings            = $menu instanceof WP_Post ? $availability->get_menu_settings( $menu ) : array( 'buffer_after' => 0 );
		$buffer_end          = $input_end->modify( '+' . $settings['buffer_after'] . ' minutes' );
		$slot_end            = $input_start->modify( '+' . $availability->get_slot_step_minutes() . ' minutes' );
		$result['total_end'] = max( $input_end, $buffer_end, $slot_end )->format( 'Y-m-d H:i:s' );
		return $result;
	}

	/**
	 * save_post() の実処理本体（#477 再入ガードから分離）。
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	private function save_post_inner( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_RESERVATIONS, $post_id ) ) {
			return;
		}

		$raw  = isset( $_POST['vkbm_booking'] ) && is_array( $_POST['vkbm_booking'] ) ? wp_unslash( $_POST['vkbm_booking'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_booking_post_data().
		$data = $this->sanitize_booking_post_data( $raw );

		$previous_status = (string) get_post_meta( $post_id, self::META_STATUS, true );

		// #474/#477 マージ対応: このメソッド自身のメタ書き込みより前にスナップショットを
		// 確保する（外部連携用のディスパッチャーへ「変更前の内容」として渡す）。#474 導入時点の
		// コメントは「投稿者変更・タイトル自動補完で発生する wp_update_post() 経由の入れ子が
		// このメソッドを再度最後まで走らせる」ことを前提に位置を決めていたが、#477 の再入ガード
		// （save_post()）により、その入れ子側の呼び出しは save_post_inner() へ到達する前に
		// return する。そのためこのスナップショット取得・後段の dispatch_change() 呼び出しは
		// 1回の保存操作につき必ず1回だけ実行される（handle_status_transition() と同じ保証）。
		// 位置自体は入れ子の有無に関わらず、この保存が変更を加える前の状態を渡すため、
		// メタ書き込み・wp_update_post() 呼び出しより前のままにしておく。
		$event_before = $this->event_dispatcher->capture_snapshot( $post_id );

		$date       = $data['date'];
		$start_time = $data['start_time'];
		$end_time   = $data['end_time'];

		$start = ( $date && $start_time ) ? $this->combine_datetime( $date, $start_time ) : '';
		$end   = ( $date && $end_time ) ? $this->combine_datetime( $date, $end_time ) : '';
		if ( Lodging_Booking::is_stay_booking( $post_id ) ) {
			// 泊の予約のチェックイン日時・チェックアウト日時は、この画面から変更できない。
			// 日付の入力欄が1つだけの時間枠向けの値で上書きして、チェックアウト日が失われるのを防ぐ。
			$start = (string) get_post_meta( $post_id, self::META_DATE_START, true );
			$end   = (string) get_post_meta( $post_id, self::META_DATE_END, true );
		}

		$resource_id          = $data['resource_id'];
		$service_id_locked    = $data['service_id'];
		$service_id_select    = $data['service_id_select'];
		$allow_service_change = $data['allow_service_change'];
		$service_id           = $allow_service_change ? ( array_key_exists( 'service_id_select', $raw ) ? $service_id_select : (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) ) : $service_id_locked;
		// 人数・担当の検証で早く中断する場合も、編集した値を復元できるようにする。
		$ticket_input_key = 'vkbm_ticket_input_' . get_current_user_id() . '_' . $post_id;
		if ( \VKBookingManager\Tickets\Ticket_Staff_Booking::is_ticket_booking( $post_id, $service_id ) ) {
			set_transient( $ticket_input_key, $raw, 5 * MINUTE_IN_SECONDS );
		}

		$customer           = $data['customer'];
		$attendee_name      = $data['attendee_name'];
		$has_attendee_name  = $data['has_attendee_name'];
		$customer_tel       = $data['customer_tel'];
		$customer_mail      = $data['customer_email'];
		$billed_total_price = $data['billed_total_price'];
		$status             = $data['status'];
		$note               = $data['note'];
		$internal_note      = $data['internal_note'];
		$is_preferred       = $data['is_staff_preferred'];
		$author_id          = \VKBookingManager\Tickets\Ticket_Staff_Booking::effective_author( $post_id, $this->sanitize_author_id( $data['author_id'] ) );
		$attachment_ids     = $data['attachment_ids'];

		// 担当スタッフと人数を確定する。1予約は分割せず単一スタッフに割り当てる。
		// #394: 指名を使うメニューでも、メニューの定員（1組の最大人数）まで複数人を申し込めるように
		// なったため、人数編集の可否は「指名の有無」では判断しない。「料金区分（guest_tiers）の有無」、
		// または「予約枠の定員機能OFFによる人数ロック」（下記 $guests_locked_by_capacity）で判断する。
		// #394 レビュー対応: 基本設定「予約枠の定員」機能OFF時はメニューの古い定員値を無視し1固定にする。
		$max_capacity = Staff_Conflict_Detector::get_menu_capacity( $service_id );
		// 入力人数が1予約あたりの上限を超えているかどうか（超過時は後段で保存を中断するため保持）。
		$guests_exceeded = false;
		// 料金区分が定義されている予約は人数編集UIが無いため、指名の有無に関わらず既存の人数・内訳をそのまま保持する。
		$has_saved_guest_tiers = $this->has_saved_guest_tiers( $post_id );
		// #394 レビュー対応（項目1）: 予約枠の定員機能がOFF（max_capacity=1）で、かつ保存済みの人数が
		// 2以上の予約も、料金区分ありと同じ「人数の表示のみ・保存済み値を保持」に倒す。この判定を
		// 欠くと <input max="1" value="3"> のような不整合な入力欄が描画され、ブラウザのネイティブ
		// 制約検証で保存自体がブロックされる（あるいは通っても guests_exceeded で中断される）。
		// render_meta_box() の $vkbm_guests_locked と対称にする。
		//
		// #394 レビュー対応（再々レビュー・項目1）: ロック判定は「フォームに人数入力欄が描画されたか」で
		// 決まる必要があり、それを決めるのは常に保存済みのメニューである。ここを新メニュー基準の
		// $max_capacity（メニュー変更時は変更後の値）で判定すると、定員5のメニューAで人数3の予約を
		// 定員1のメニューBへ切り替えて保存したとき「1===1 && 3>1」でロックが誤って成立し、
		// guests_exceeded の検証を素通りして人数3のまま保存されてしまう（fail-open の回帰）。
		// クランプ・上限超過判定に使う $max_capacity は引き続き新メニュー基準のままでよい
		// （そちらは「これから確定する値」の妥当性チェックのため）。
		$saved_service_id          = (int) get_post_meta( $post_id, self::META_SERVICE_ID, true );
		$existing_guests           = max( 1, (int) get_post_meta( $post_id, self::META_GUESTS, true ) );
		$guests_locked_by_capacity = 1 === Staff_Conflict_Detector::get_menu_capacity( $saved_service_id ) && $existing_guests > 1;
		// 泊の予約は人数・合計金額が予約確定時に泊数込みで決まっているため、人数も保存済みの値で固定する。
		$is_stay_booking = Lodging_Booking::is_stay_booking( $post_id );
		if ( $has_saved_guest_tiers || $guests_locked_by_capacity || $is_stay_booking ) {
			$guests = $existing_guests;
		} else {
			// 料金区分未定義：指名の有無に関わらず、送信された人数を 1〜max_capacity にクランプする。
			// 上限超過は黙ってクランプ保存せず、後段で保存を中断する（フロントの上限超過エラーと対称）。
			// #394 レビュー対応（項目6）: 人数欄が未送信（null）の場合は、黙って1へ巻き戻さず
			// 保存済みの人数へフォールバックする（多層防御。通常の画面操作では発火しない）。
			$requested_guests = null === $data['guests'] ? $existing_guests : (int) $data['guests'];
			$guests_exceeded  = $requested_guests > $max_capacity;
			$guests           = max( 1, min( $max_capacity, $requested_guests ) );
		}

		// 競合チェックと保存で同じ占有終了を使い、保存のたびにバッファが消えるのを防ぐ。
		$occupancy                    = $this->resolve_occupancy( $post_id, $start, $end, $service_id );
		$start                        = $occupancy['start'];
		$end                          = $occupancy['end'];
		$total_end                    = $occupancy['total_end'];
		$has_conflict_relevant_change = $occupancy['is_new'] || $occupancy['time_changed']
			|| $service_id !== $saved_service_id
			|| (int) get_post_meta( $post_id, self::META_RESOURCE_ID, true ) !== $resource_id
			|| $guests !== $existing_guests || $status !== $previous_status;
		// 保存前とロック取得後に同じ判定を使う。保存できる重複の警告は、最後に行った判定の結果を保存後に出す。
		$conflict_warning = '';
		$check_conflict   = function () use ( $post_id, $resource_id, $start, $end, $total_end, $service_id, $guests, $status, $has_conflict_relevant_change, &$conflict_warning ) {
			$conflict_warning = '';
			if ( ! self::is_staff_check_target_status( $status ) ) {
				return true;
			}
			$conflicts = Staff_Conflict_Detector::get_admin_conflicts( $post_id, $start, $end, $total_end, $service_id, $guests );
			if ( ! in_array( $resource_id, $conflicts['ids'], true ) ) {
				return true;
			}
			$blocks  = ! Staff_Conflict_Detector::is_staff_overlap_allowed_in_admin()
				&& ( $has_conflict_relevant_change || in_array( $resource_id, $conflicts['service_time_conflict_ids'], true ) );
			$message = $this->get_staff_conflict_message( $post_id, $resource_id, $blocks ? self::ADMIN_NOTICE_TYPE_ERROR : self::ADMIN_NOTICE_TYPE_WARNING, in_array( $resource_id, $conflicts['buffer_ids'], true ) );
			if ( $blocks ) {
				return new \WP_Error( 'staff_conflict', $message );
			}
			$conflict_warning = $message;
			return true;
		};

		// 担当スタッフをサーバー側で競合判定する。
		// キャンセル・無断キャンセルは枠を消費しないため競合判定を行わない（他の集計と同じ扱い）。
		// #446 安藤さんレビュー対応: 判定を is_staff_check_target_status() に切り出し、
		// プルダウン直下の競合警告の表示条件（render_meta_box）・JS再判定と基準を揃える。
		if ( self::is_staff_check_target_status( $status ) ) {
			// 入力人数が1予約あたりの上限を超えている場合は、黙ってクランプ保存せずに中断する。
			// 競合判定より前に弾くことで、無駄な競合クエリも避ける。
			if ( $guests_exceeded ) {
				$this->set_guests_exceeded_notice( $post_id, $max_capacity );
				return;
			}

			// 担当スタッフが割り当てられていない予約は、他予約でスタッフが埋まると対応できないため保存を中断する。
			if ( Staff_Conflict_Detector::is_staff_unassigned( $status, $resource_id ) ) {
				$this->set_staff_required_notice( $post_id );
				return;
			}

			$conflict_result = $check_conflict();
			if ( is_wp_error( $conflict_result ) ) {
				$this->push_admin_notice( $post_id, $conflict_result->get_error_message(), self::ADMIN_NOTICE_TYPE_ERROR, true, 'staff_conflict' );
				return;
			}
		}

		// 基本料金は管理画面から編集させない（POST値は信頼しない）.
		// 予約時点のスナップショットは後から更新しない（過去データで未保存の場合のみ補完する）.
		$service_base_price              = '';
		$should_fill_base_price_snapshot = ! metadata_exists( 'post', $post_id, self::META_SERVICE_BASE_PRICE );
		if ( $should_fill_base_price_snapshot && $service_id > 0 ) {
			$raw_price          = get_post_meta( $service_id, '_vkbm_base_price', true );
			$service_base_price = ( '' !== $raw_price && is_numeric( $raw_price ) ) ? max( 0, (int) $raw_price ) : '';
		}

		$ticket_save   = function () use ( $post_id, $post, $has_attendee_name, $attendee_name, $author_id, $start, $end, $total_end, $resource_id, $service_id, $saved_service_id, $should_fill_base_price_snapshot, $service_base_price, $guests, $is_stay_booking, $billed_total_price, $customer, $customer_tel, $customer_mail, $raw, $attachment_ids, $status, $note, $internal_note, $is_preferred ) {
			// issue #870: 匿名化済みの予約は、個人情報の欄と投稿者（予約者）を書き換えない。
			// 編集画面は表示のみにしているが、送信された値で入れ直されないよう保存処理でも止める。
			$is_anonymized = Booking_Anonymizer::is_anonymized( $post_id );
			if ( ! $is_anonymized && $has_attendee_name ) {
				// 名前だけを別の人に書き換えた場合、古い利用者 ID のまま重複を判定させない。
				if ( class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE ) && (string) get_post_meta( $post_id, self::META_ATTENDEE_NAME, true ) !== $attendee_name ) {
					update_post_meta( $post_id, Booking_Attendee_Resolver::META_ID, Booking_Attendee_Resolver::ID_MANUAL );
				}
				$this->update_meta_value( $post_id, self::META_ATTENDEE_NAME, $attendee_name );
			}

			// 予約者の変更は、検索 API と同じ list_users 権限を持つユーザーだけに許可する。
			if ( ! $is_anonymized && $author_id > 0 && (int) $post->post_author !== $author_id && current_user_can( 'list_users' ) ) {
				// Update booking author when a valid user is selected.
				// 有効なユーザーが選択された場合に予約投稿者を更新する.
				// 投稿者 0 の予約（ゲスト予約など）でも付け替えられるよう、許可の印を立てて保存する。
				Booking_Source::allow_author_change(
					$post_id,
					static function () use ( $post_id, $author_id ) {
						return wp_update_post(
							array(
								'ID'          => $post_id,
								'post_author' => $author_id,
							)
						);
					}
				);
				if ( (int) get_post_field( 'post_author', $post_id ) === $author_id ) {
					delete_post_meta( $post_id, Booking_User_Deletion::META_AUTHOR_DELETED_AT );
				}
				// 付け替え先の会員の名簿とは無関係になるため、ID は手入力扱いへ置き換える。名前・番号の写しは残す。
				update_post_meta( $post_id, Booking_Attendee_Resolver::META_ID, Booking_Attendee_Resolver::ID_MANUAL );
			}

			$this->update_meta_value( $post_id, self::META_DATE_START, $start );
			$this->update_meta_value( $post_id, self::META_DATE_END, $end );
			$this->update_meta_value( $post_id, self::META_TOTAL_END, $total_end );
			$this->update_meta_value( $post_id, self::META_RESOURCE_ID, $resource_id );
			$this->update_meta_value( $post_id, self::META_SERVICE_ID, $service_id );
			// 新規作成・メニュー変更のときだけ表記を固定し、人数だけの編集では保持する。
			if ( $service_id > 0 && $service_id !== $saved_service_id ) {
				Service_Menu_Post_Type::save_booking_guests_labels( $post_id, $service_id );
			}
			if ( $should_fill_base_price_snapshot ) {
				$this->update_meta_value_allow_zero( $post_id, self::META_SERVICE_BASE_PRICE, $service_base_price );
				// 料金の単位も同じタイミングで予約に固定する（1ツアーあたりのときだけ保存）。保存しないと、管理画面で新規に作った予約の合計が人数倍になる。
				if ( $service_id > 0 && Service_Menu_Post_Type::is_price_per_booking( $service_id ) ) {
					update_post_meta( $post_id, Booking_Price::META_BOOKING_PRICE_UNIT, Booking_Price::UNIT_PER_BOOKING );
				}
			}

			// 予約人数を保存する。
			$this->update_meta_value( $post_id, self::META_GUESTS, (string) $guests );

			// 基本料金合計は「基本料金スナップショット × 人数（＋指名料）」で常に再計算する。
			// 人数を編集した場合に合計へ反映させるため、スナップショット有無に関わらず更新する
			// （単価のスナップショットは保持されるため、予約時点の価格は維持される）。
			$base_price_for_total = metadata_exists( 'post', $post_id, self::META_SERVICE_BASE_PRICE )
			? (int) get_post_meta( $post_id, self::META_SERVICE_BASE_PRICE, true )
			: ( '' === $service_base_price ? 0 : (int) $service_base_price );
			// 指名料は予約時点で保存したスナップショット（META_NOMINATION_FEE）を基本そのまま使用する。
			// 合計が既に保存済みの予約は、指名機能を後から無効化しても請求済みの料金履歴を保つためゼロにしない。
			// ただし「合計未保存（旧データ）かつ 指名OFF」のときは、表示側（一覧列・編集画面）が指名料を
			// 除外して再計算するのに合わせ、保存側でも指名料を含めない（表示と保存の整合）。
			$nomination_fee_for_total = max( 0, (int) get_post_meta( $post_id, self::META_NOMINATION_FEE, true ) );
			// #391: サイト全体の判定からメニュー単位の判定へ置き換え。
			if ( ! metadata_exists( 'post', $post_id, self::META_BASE_TOTAL_PRICE ) && ! Staff_Editor::is_nomination_enabled_for_menu( $service_id ) ) {
				$nomination_fee_for_total = 0;
			}
			// 料金区分が定義されている予約は、人数編集UIが無く内訳が確定しているため、
			// 保存済みの区分内訳（Σ 区分料金 × 区分人数）＋指名料で合計を再計算する。
			// 区分未定義は従来どおり 基本料金スナップショット × 人数 ＋指名料。
			$saved_guest_tiers       = $this->get_saved_guest_tiers( $post_id );
			$saved_extra_guests      = Booking_Price::normalize_extra_guests( get_post_meta( $post_id, Booking_Price::META_BOOKING_EXTRA_GUESTS, true ) );
			$saved_extra_guest_tiers = $saved_extra_guests['tiers'] ?? array();
			if ( $is_stay_booking && metadata_exists( 'post', $post_id, self::META_BASE_TOTAL_PRICE ) ) {
				// 泊の予約の合計は予約確定時に「（プラン料金＋客室の追加料金）× 泊数」で保存済み。ここでは作り直さず保持する。
				$base_total_price = max( 0, (int) get_post_meta( $post_id, self::META_BASE_TOTAL_PRICE, true ) );
			} else {
				// 計算は Booking_Price に集約している。1ツアーあたりの予約は、人数を編集しても合計が変わらない。
				$base_total_price = Booking_Price::calculate_total(
					array(
						'price_unit'        => get_post_meta( $post_id, Booking_Price::META_BOOKING_PRICE_UNIT, true ),
						'base_price'        => $base_price_for_total,
						'guests'            => $guests,
						'guest_tiers'       => $saved_guest_tiers,
						// 1ツアーあたりは、予約時点に保存した追加料金の内訳を使う（人数編集UIが無く、内訳は確定している。#1003）。
						'extra_guest_tiers' => $saved_extra_guest_tiers,
						'nomination_fee'    => $nomination_fee_for_total,
					)
				);
			}
			$this->update_meta_value_allow_zero( $post_id, self::META_BASE_TOTAL_PRICE, $base_total_price );
			$this->update_meta_value_allow_zero( $post_id, self::META_BILLED_TOTAL_PRICE, $billed_total_price );
			if ( ! $is_anonymized ) {
				$this->update_meta_value( $post_id, self::META_CUSTOMER, $customer );
				$this->update_meta_value( $post_id, self::META_CUSTOMER_TEL, $customer_tel );
				$this->update_meta_value( $post_id, self::META_CUSTOMER_MAIL, $customer_mail );
				if ( $is_stay_booking && array_key_exists( 'customer_address_full', $raw ) ) {
					$address = Customer_Address::sanitize_and_validate( $raw['customer_address_full'] );
					if ( is_wp_error( $address ) ) {
						set_transient( Customer_Address::booking_input_key( $post_id ), Customer_Address::sanitize_for_redisplay( $raw['customer_address_full'] ), 5 * MINUTE_IN_SECONDS );
						$this->push_admin_notice( $post_id, $address->get_error_message(), self::ADMIN_NOTICE_TYPE_ERROR );
					} else {
						delete_transient( Customer_Address::booking_input_key( $post_id ) );
						$this->update_meta_value( $post_id, Customer_Address::BOOKING_META, wp_slash( $address ) );
					}
				}
			}
			$this->update_attachment_meta( $post_id, $attachment_ids );
			$this->update_meta_value( $post_id, self::META_STATUS, $status );
			if ( ! $is_anonymized ) {
				$this->update_meta_value( $post_id, self::META_NOTE, $note );
				$this->update_meta_value( $post_id, self::META_INTERNAL_NOTE, $internal_note );
			}
			// 予約時の入力項目（#1147）の回答。欄が送られた保存だけ更新する（匿名化済みの予約は読み取り専用）。
			if ( ! $is_anonymized && array_key_exists( 'custom_fields', $raw ) ) {
				self::update_custom_fields_meta( $post_id, $raw['custom_fields'] );
			}
			// #828: 泊の予約は編集画面に指名区分を出さないため、欄が送られない。保存済みの泊数で判定し、
			// 保存済みの指名区分を保つ（空の値を渡すとメタが削除されてしまう）。
			if ( ! $is_stay_booking ) {
				$this->update_meta_value( $post_id, self::META_IS_PREFERRED, $is_preferred );
			}

			$this->maybe_update_post_title( $post_id, get_post( $post_id ), $customer, $start );

			return $post_id;
		};
		$ticket_result = \VKBookingManager\Tickets\Ticket_Staff_Booking::save(
			$post_id,
			$author_id,
			$service_id,
			$date,
			$guests_exceeded ? $requested_guests : $guests,
			$status,
			$ticket_save,
			array(
				'expected_status' => isset( $raw['expected_status'] ) ? sanitize_key( $raw['expected_status'] ) : null,
				'resource'        => $resource_id,
				'start'           => $start,
				'end'             => $total_end,
				'check_conflict'  => $check_conflict,
			)
		);
		if ( is_wp_error( $ticket_result ) ) {
			$this->push_admin_notice( $post_id, $ticket_result->get_error_message(), self::ADMIN_NOTICE_TYPE_ERROR, true, $ticket_result->get_error_code() );
			set_transient( 'vkbm_ticket_input_' . get_current_user_id() . '_' . $post_id, $raw, 5 * MINUTE_IN_SECONDS );
			return;
		}

		if ( '' !== $conflict_warning ) {
			$this->push_admin_notice( $post_id, $conflict_warning, self::ADMIN_NOTICE_TYPE_WARNING );
		}
		delete_transient( $ticket_input_key );
		$this->maybe_optimize_booking_attachments( $attachment_ids );
		if ( $this->notification_service ) {
			$this->notification_service->handle_status_transition( $post_id, $previous_status, $status );
		}

		// #474: 保存完了後に外部連携用のディスパッチャーへ通知する。種別（作成/確定/変更/
		// キャンセル）の判定はディスパッチャー側が行う（クラス doc コメント参照）。
		$this->event_dispatcher->dispatch_change( $post_id, $event_before );
	}

	/**
	 * 予約一覧の列を設定する。
	 *
	 * @param array<string, string> $columns 既存の列。
	 * @return array<string, string>
	 */
	public function register_columns( array $columns ): array {
		$new                              = array();
		$new['cb']                        = $columns['cb'] ?? '';
		$new['title']                     = __( 'Reservation title', 'vk-booking-manager' );
		$new['vkbm_booking_reserver']     = __( 'Reserved name', 'vk-booking-manager' );
		$new['vkbm_booking_datetime']     = __( 'Reservation date and time', 'vk-booking-manager' );
		$new['vkbm_booking_service']      = \vkbm_get_admin_menu_label_text( __( 'Menu', 'vk-booking-manager' ), '%s' );
		$new['vkbm_booking_resource']     = __( 'In charge', 'vk-booking-manager' );
		$new['vkbm_booking_status']       = __( 'Reservation status', 'vk-booking-manager' );
		$new['vkbm_booking_billed_total'] = __( 'Total billing amount', 'vk-booking-manager' );

		return $new;
	}

	/**
	 * 予約者名列に必要な保存値と現在の権限を取得する。
	 *
	 * @param int $post_id 予約ID。
	 * @return array<string, string> 行の種類と表示文字列。
	 */
	private function get_booking_customer_column_rows( int $post_id ): array {
		// 匿名化済みなら個人情報を読み込まない。
		if ( Booking_Anonymizer::is_anonymized( $post_id ) ) {
			return self::get_customer_column_rows( '', '', null, false, true, false, false );
		}
		$user          = get_userdata( (int) get_post_field( 'post_author', $post_id ) );
		$rows          = self::get_customer_column_rows(
			(string) get_post_meta( $post_id, self::META_CUSTOMER, true ),
			(string) get_post_meta( $post_id, self::META_CUSTOMER_TEL, true ),
			$user ? $user : null,
			$user ? Reserver_Matcher::is_staff( $user ) : false,
			false,
			current_user_can( 'list_users' ),
			$user ? Reserver_Matcher::is_site_member( $user ) : false
		);
		$attendee      = Booking_Attendee_Display::get( $post_id, $this->get_display_settings() );
		$attendee_rows = array();
		if ( '' !== $attendee['name'] ) {
			$attendee_rows['attendee'] = sprintf(
				/* translators: 1: Attendee name field label, 2: Attendee name. */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				\VKBookingManager\Common\Attendee_Name::get_label(),
				$attendee['name']
			);
		}
		if ( '' !== $attendee['number'] ) {
			$attendee_rows['attendee_number'] = sprintf(
				/* translators: 1: Customer number label, 2: Customer number. */
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				Booking_Attendee_Resolver::get_number_label( $this->get_display_settings() ),
				$attendee['number']
			);
		}
		if ( array() !== $attendee_rows ) {
			$rows = array_merge( array( 'name' => $rows['name'] ), $attendee_rows, array_diff_key( $rows, array( 'name' => true ) ) );
		}

		// ゲスト予約（会員登録なしの予約）は、会員の「予約アカウント」が出る位置に「ゲスト予約」と出す。
		if ( Guest_Booking_Admin::is_guest_booking( $post_id ) ) {
			$rows['guest'] = __( 'Guest booking', 'vk-booking-manager' );
		}

		/**
		 * 予約一覧の予約者名の列に出す行を差し替える口（外部カレンダーから取り込んだ予約の表示に使う）。
		 *
		 * @param array<string, string> $rows    行の種類と未エスケープの表示文字列。
		 * @param int                   $post_id 予約ID。
		 */
		return apply_filters( 'vkbm_booking_customer_column_rows', $rows, $post_id );
	}

	/**
	 * 入力値から予約者名列の行を決定する。
	 *
	 * @param string        $customer_name 予約に保存された顧客名。
	 * @param string        $tel 保存された電話番号。
	 * @param \WP_User|null $user 予約者（存在しなければnull）。
	 * @param bool          $is_staff 予約者が現在スタッフか。
	 * @param bool          $is_anonymized 匿名化済みか。
	 * @param bool          $can_list_users 閲覧者がユーザー一覧を見られるか。
	 * @param bool          $is_site_member 予約者がこのサイトに所属するか。
	 * @return array<string, string> 行の種類と未エスケープの表示文字列。
	 */
	public static function get_customer_column_rows( string $customer_name, string $tel, ?\WP_User $user, bool $is_staff, bool $is_anonymized, bool $can_list_users, bool $is_site_member ): array {
		if ( $is_anonymized ) {
			return array( 'name' => __( 'Anonymized', 'vk-booking-manager' ) );
		}

		// 顧客名が空なら、サイト所属の会員名だけを補完する。
		$account_name = $user && $user->exists() && $is_site_member && ! $is_staff ? VKBM_Helper::get_user_display_name( $user ) : '';
		$name         = '' !== trim( $customer_name ) ? $customer_name : ( '' !== $account_name ? $account_name : __( 'Name not entered', 'vk-booking-manager' ) );
		$rows         = array( 'name' => $name );

		// 携帯電話と代表的な固定電話の番号を読みやすく区切る。
		if ( '' !== $tel ) {
			if ( preg_match( '/^(0[5789]0)([0-9]{4})([0-9]{4})$/', $tel, $matches ) || preg_match( '/^(0[36])([0-9]{4})([0-9]{4})$/', $tel, $matches ) || preg_match( '/^(0[0-9]{2})([0-9]{3})([0-9]{4})$/', $tel, $matches ) ) {
				$tel = $matches[1] . '-' . $matches[2] . '-' . $matches[3];
			}
			$rows['tel'] = $tel;
		}

		// 検索語の文字数制限を使わず、名前全体の半角・全角空白だけを除いて比較する。
		if ( $can_list_users && '' !== $account_name && str_replace( array( ' ', '　' ), '', $name ) !== str_replace( array( ' ', '　' ), '', $account_name ) ) {
			/* translators: %s: 予約を所有する会員の現在の名前。 */
			$rows['account'] = sprintf( __( 'Booking account: %s', 'vk-booking-manager' ), $account_name );
		}
		return $rows;
	}

	/**
	 * 予約一覧の独自列を出力する。
	 *
	 * @param string $column  列名。
	 * @param int    $post_id 予約ID。
	 */
	public function render_column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'vkbm_booking_reserver':
				foreach ( $this->get_booking_customer_column_rows( $post_id ) as $type => $text ) {
					printf( '<div class="vkbm-booking-customer-column__%s%s">%s</div>', esc_attr( $type ), 'tel' === $type ? ' text-nowrap' : '', esc_html( $text ) );
				}
				break;
			case 'vkbm_booking_datetime':
				$start = get_post_meta( $post_id, self::META_DATE_START, true );
				$end   = get_post_meta( $post_id, self::META_DATE_END, true );

				if ( $start && $end && Lodging_Booking::is_stay_booking( $post_id ) ) {
					// 泊の予約は、チェックイン日時〜チェックアウト日時と泊数を表示する。
					foreach ( $this->format_stay_datetime_admin( $post_id, (string) $start, (string) $end, true ) as $line_index => $line ) {
						if ( $line_index > 0 ) {
							echo '<br><span class="vkbm-booking-estimated-check-in-time">' . esc_html( $line ) . '</span>';
						} else {
							echo esc_html( $line );
						}
					}
				} elseif ( $start ) {
					echo esc_html( $this->format_datetime_admin( $start ) );
					if ( $end ) {
						echo esc_html( ' - ' . $this->format_datetime_admin( $end, 'time' ) );
					}
				} else {
					esc_html_e( 'Not set', 'vk-booking-manager' );
				}
				break;

			case 'vkbm_booking_resource':
				$resource_id = (int) get_post_meta( $post_id, self::META_RESOURCE_ID, true );
				if ( $resource_id ) {
					$resource = get_post( $resource_id );
					echo esc_html( $resource ? $resource->post_title : __( 'Not clear', 'vk-booking-manager' ) );
				} else {
					esc_html_e( 'Not set', 'vk-booking-manager' );
				}

				// #431: 予約一覧にも希望タグを表示する（担当名の付近）。
				$column_tag_ids    = get_post_meta( $post_id, self::META_RESOURCE_TAG_IDS, true );
				$column_tag_ids    = is_array( $column_tag_ids ) ? array_map( 'intval', $column_tag_ids ) : array();
				$column_tag_labels = Resource_Tag_Taxonomy::get_labels_for_tag_ids( $column_tag_ids );
				if ( ! empty( $column_tag_labels ) ) {
					printf(
						'<br /><span class="vkbm-booking-resource-tag-column">%1$s: %2$s</span>',
						esc_html__( 'Requested tag', 'vk-booking-manager' ),
						esc_html( implode( ', ', $column_tag_labels ) )
					);
				}
				break;
			case 'vkbm_booking_service':
				$service_id = (int) get_post_meta( $post_id, self::META_SERVICE_ID, true );
				if ( $service_id ) {
					$service = get_post( $service_id );
					echo esc_html( $service ? $service->post_title : __( 'Not clear', 'vk-booking-manager' ) );
				} else {
					esc_html_e( 'Not set', 'vk-booking-manager' );
				}
				break;

			case 'vkbm_booking_status':
				$status  = (string) get_post_meta( $post_id, self::META_STATUS, true );
				$options = $this->get_status_options();
				echo esc_html( $options[ $status ] ?? __( 'Not clear', 'vk-booking-manager' ) );
				// #477 安藤さん・植草さんレビュー対応: クイック編集（booking-quick-edit.js）が、
				// 担当スタッフ未割当の行では枠を消費するステータスの選択肢を選べなくするために
				// 参照するデータ。data-resource-id は 0 のとき未割当を表す。data-edit-url は
				// 「編集画面から担当を設定してください」という案内から実際に飛べる先
				// （design-rules.md「〇〇〇から設定してください」には移動導線を添える）。
				$column_status_resource_id = (int) get_post_meta( $post_id, self::META_RESOURCE_ID, true );
				$column_edit_url           = (string) get_edit_post_link( $post_id, 'raw' );
				printf(
					'<span class="vkbm-booking-qe" data-status="%1$s" data-resource-id="%2$s" data-edit-url="%3$s" data-ticket-messages="%4$s"></span>',
					esc_attr( $status ),
					esc_attr( (string) $column_status_resource_id ),
					esc_attr( $column_edit_url ),
					esc_attr( wp_json_encode( \VKBookingManager\Tickets\Ticket_Staff_Booking::status_messages( $post_id ) ) )
				);
				break;
			case 'vkbm_booking_billed_total':
				// 予約人数（複数人予約）。未設定の既存予約は1名として扱う。
				$guests = max( 1, (int) get_post_meta( $post_id, self::META_GUESTS, true ) );
				// このコラムの対象予約が紐づくサービスメニューID（#391のメニュー単位判定に使う）。
				$service_menu_id = (int) get_post_meta( $post_id, self::META_SERVICE_ID, true );
				// 基本料金スナップショット。未保存の旧予約はメニューの _vkbm_base_price をフォールバックに使う（render_meta_box と同じ挙動）。
				$has_base_price_snapshot = metadata_exists( 'post', $post_id, self::META_SERVICE_BASE_PRICE );
				if ( $has_base_price_snapshot ) {
					$service_base_price = (int) get_post_meta( $post_id, self::META_SERVICE_BASE_PRICE, true );
				} else {
					$service_base_price = $service_menu_id > 0 ? max( 0, (int) get_post_meta( $service_menu_id, '_vkbm_base_price', true ) ) : 0;
				}
				$has_base_total = metadata_exists( 'post', $post_id, self::META_BASE_TOTAL_PRICE );
				// 合計未保存の旧データの再計算は Booking_Price に集約している（予約時点の料金の単位を使う）。
				$column_price_unit = get_post_meta( $post_id, Booking_Price::META_BOOKING_PRICE_UNIT, true );
				$base_total        = $has_base_total
					? (int) get_post_meta( $post_id, self::META_BASE_TOTAL_PRICE, true )
					: Booking_Price::calculate_total(
						array(
							'price_unit'     => $column_price_unit,
							'base_price'     => $service_base_price,
							'guests'         => $guests,
							'nomination_fee' => (int) get_post_meta( $post_id, self::META_NOMINATION_FEE, true ),
						)
					);
				// 保存済みの合計（META_BASE_TOTAL_PRICE）は予約確定時の金額なので上書きしない。
				// 合計未保存の旧データのみ、（このメニューで）指名OFF時に指名料を除いて再計算する（#391）。
				if ( ! $has_base_total && ! Staff_Editor::is_nomination_enabled_for_menu( $service_menu_id ) ) {
					$base_total = Booking_Price::calculate_service_total(
						array(
							'price_unit' => $column_price_unit,
							'base_price' => $service_base_price,
							'guests'     => $guests,
						)
					);
				}

				$has_billed_total = metadata_exists( 'post', $post_id, self::META_BILLED_TOTAL_PRICE );
				if ( ! $has_billed_total && Booking_Price::is_booking_price_hidden( $post_id ) ) {
					echo '—';
					break;
				}
				$amount = $has_billed_total ? (int) get_post_meta( $post_id, self::META_BILLED_TOTAL_PRICE, true ) : $base_total;
				$amount = max( 0, (int) $amount );

				echo esc_html( VKBM_Helper::format_currency( (int) $amount ) );
				break;
		}
	}

	/**
	 * Mark sortable columns.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function sortable_columns( array $columns ): array {
		$columns['vkbm_booking_datetime'] = 'vkbm_booking_datetime';
		$columns['vkbm_booking_status']   = 'vkbm_booking_status';
		return $columns;
	}

	/**
	 * Adjust query for sortable columns.
	 *
	 * @param WP_Query $query Query.
	 */
	public function handle_sortable_query( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( Booking_Post_Type::POST_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}

		$orderby = $query->get( 'orderby' );

		if ( 'vkbm_booking_datetime' === $orderby ) {
			$query->set( 'meta_key', self::META_DATE_START );
			$query->set( 'orderby', 'meta_value' );
		} elseif ( 'vkbm_booking_status' === $orderby ) {
			$query->set( 'meta_key', self::META_STATUS );
			$query->set( 'orderby', 'meta_value' );
		}
	}

	/**
	 * Render Quick Edit fields for booking status.
	 *
	 * @param string $column_name Column key.
	 * @param string $post_type   Post type.
	 */
	public function render_quick_edit_fields( string $column_name, string $post_type ): void {
		if ( Booking_Post_Type::POST_TYPE !== $post_type ) {
			return;
		}

		if ( 'vkbm_booking_status' !== $column_name ) {
			return;
		}

		// Render once (WordPress calls this per visible custom column).
		static $rendered = false;
		if ( $rendered ) {
			return;
		}
		$rendered = true;

		wp_nonce_field( 'vkbm_booking_quick_edit', '_vkbm_booking_quick_nonce' );
		?>
		<fieldset class="inline-edit-col-right vkbm-booking-quick-edit">
			<div class="inline-edit-col">
				<div class="inline-edit-group">
					<label>
						<span class="title"><?php esc_html_e( 'Reservation status', 'vk-booking-manager' ); ?></span>
						<span class="input-text-wrap">
							<select name="vkbm_booking[status]" class="vkbm-qe-booking-status">
								<?php foreach ( $this->get_status_options() as $status_key => $label ) : ?>
									<option value="<?php echo esc_attr( $status_key ); ?>">
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</span>
					</label>
				</div>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Persist Quick Edit submissions for booking status.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post instance.
	 * @param bool    $update  Whether this is an existing post being updated.
	 */
	public function save_quick_edit( int $post_id, WP_Post $post, bool $update ): void {
		if ( \VKBookingManager\Tickets\Ticket_Staff_Booking::is_saving( $post_id ) || ! $update ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( Booking_Post_Type::POST_TYPE !== $post->post_type ) {
			return;
		}

		if ( ! isset( $_POST['_vkbm_booking_quick_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['_vkbm_booking_quick_nonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		if ( ! wp_verify_nonce( $nonce, 'vkbm_booking_quick_edit' ) ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_RESERVATIONS, $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST['vkbm_booking'] ) || ! is_array( $_POST['vkbm_booking'] ) ) {
			return;
		}

		$status = isset( $_POST['vkbm_booking']['status'] ) ? $this->sanitize_status( sanitize_text_field( wp_unslash( $_POST['vkbm_booking']['status'] ) ) ) : '';
		if ( '' === $status ) {
			return;
		}

		// #477: 通知メール送信（handle_status_transition）は変更前ステータスを必要とするため、
		// 上書き保存する前に取得しておく（編集画面の save_post_inner() と同じ順序）。
		// 次のガード判定でも「実際にステータスが変わるかどうか」の比較に使う。
		$previous_status = (string) get_post_meta( $post_id, self::META_STATUS, true );

		// #477 レビュー対応（安藤さん・植草さん指摘）: 編集画面（save_post_inner）は、枠を消費する
		// ステータスへ変更するとき担当スタッフが未割当なら保存ごと中断している。
		// クイック編集はこの検証を通らないため、担当者が未割当のまま「確定」にでき、
		// さらに確定通知メールまで飛んでしまう（メールは取り消せない）。
		// スコープは最小限にとどめ、担当スタッフ未割当のガードだけをここでも行う
		// （スタッフ競合判定・人数上限判定まで共有しなかった理由は本 PR の報告を参照）。
		// ステータスが実際に変わるとき（$status !== $previous_status）だけ判定する。
		// 変わらない場合まで対象にすると、担当スタッフ未割当の予約でステータス以外の
		// 変更（タイトル修正など、確定状態を保ったままの再保存）をしただけでも保存ごと
		// 中断されてしまい、この不具合修正が始まる前は成功していた操作まで巻き込む。
		//
		// #474/#477 マージ対応: このガードで return する（担当スタッフ未割当のため保存を
		// 中断する）場合、下の capture_snapshot() / dispatch_change() の手前で return するため、
		// 何も変更されていないのに外部連携イベントが発火することはない。
		if ( $status !== $previous_status && self::is_staff_check_target_status( $status ) ) {
			$resource_id = (int) get_post_meta( $post_id, self::META_RESOURCE_ID, true );
			if ( Staff_Conflict_Detector::is_staff_unassigned( $status, $resource_id ) ) {
				$this->set_staff_required_notice( $post_id );
				return;
			}
		}

		// #474: メタ書き込みより前にスナップショットを確保する（save_post_inner() と同じ順序）。
		// 上記ガードの return より後に置くことで、保存が中断されたときは外部連携イベントを
		// 発火させない。
		$event_before = $this->event_dispatcher->capture_snapshot( $post_id );

		$ticket_result = \VKBookingManager\Tickets\Ticket_Staff_Booking::save(
			$post_id,
			(int) get_post_field( 'post_author', $post_id ),
			(int) get_post_meta( $post_id, '_vkbm_booking_service_id', true ),
			substr( (string) get_post_meta( $post_id, '_vkbm_booking_service_start', true ), 0, 10 ),
			max( 1, (int) get_post_meta( $post_id, '_vkbm_booking_guests', true ) ),
			$status,
			static function () use ( $post_id, $status ) {
				update_post_meta( $post_id, '_vkbm_booking_status', $status );
				return $post_id;
			},
			array( 'expected_status' => isset( $_POST['vkbm_booking']['expected_status'] ) ? sanitize_key( wp_unslash( $_POST['vkbm_booking']['expected_status'] ) ) : null )
		);
		if ( is_wp_error( $ticket_result ) ) {
			$this->push_admin_notice( $post_id, $ticket_result->get_error_message(), self::ADMIN_NOTICE_TYPE_ERROR, true, $ticket_result->get_error_code() );
			return;
		}

		// #477: クイック編集は編集画面と異なり通知メール送信の入口を一度も呼んでいなかったため、
		// 編集画面（save_post_inner）と同じ入口を同じ条件で呼び、挙動を揃える。
		// handle_status_transition() 自身が「確定への変化時のみ送信」を判定するため、
		// ここで通知の種類・条件を新たに増やすことはない。
		if ( $this->notification_service ) {
			$this->notification_service->handle_status_transition( $post_id, $previous_status, $status );
		}

		// #474: 保存完了後に外部連携用のディスパッチャーへ通知する。種別（作成/確定/変更/
		// キャンセル）の判定はディスパッチャー側が行う（クラス doc コメント参照）。
		// save_post_inner() と同じく、通知メール呼び出しの直後に置く。
		$this->event_dispatcher->dispatch_change( $post_id, $event_before );
	}

	/**
	 * Sanitize raw booking POST data. All values are sanitized at read time.
	 *
	 * @param array<string, mixed> $raw Raw POST data.
	 * @return array<string, mixed> Sanitized data with keys: date, start_time, end_time, resource_id, service_id, service_id_select, allow_service_change, customer, customer_tel, customer_email, billed_total_price, status, note, internal_note, is_staff_preferred, author_id, attachment_ids, guests.
	 */
	private function sanitize_booking_post_data( array $raw ): array {
		$date                 = isset( $raw['date'] ) ? $this->sanitize_date( sanitize_text_field( (string) $raw['date'] ) ) : '';
		$start_time           = isset( $raw['start_time'] ) ? $this->sanitize_time( sanitize_text_field( (string) $raw['start_time'] ) ) : '';
		$end_time             = isset( $raw['end_time'] ) ? $this->sanitize_time( sanitize_text_field( (string) $raw['end_time'] ) ) : '';
		$resource_id          = isset( $raw['resource_id'] ) ? $this->sanitize_resource_id( (int) $raw['resource_id'] ) : 0;
		$service_id           = isset( $raw['service_id'] ) ? $this->sanitize_service_id( (int) $raw['service_id'] ) : 0;
		$service_id_select    = isset( $raw['service_id_select'] ) ? $this->sanitize_service_id( (int) $raw['service_id_select'] ) : 0;
		$allow_service_change = isset( $raw['allow_service_change'] );
		$customer             = isset( $raw['customer'] ) ? sanitize_text_field( (string) $raw['customer'] ) : '';
		$has_attendee_name    = array_key_exists( 'attendee_name', $raw );
		$attendee_name        = \VKBookingManager\Common\Attendee_Name::sanitize( $raw['attendee_name'] ?? '' );
		// 電話番号を正規化する：全角数字を半角に変換し、数字以外の文字（ハイフン・スペース・括弧など）を除去する.
		$customer_tel       = isset( $raw['customer_tel'] ) ? VKBM_Helper::normalize_phone_number( sanitize_text_field( (string) $raw['customer_tel'] ) ) : '';
		$customer_email     = isset( $raw['customer_email'] ) ? $this->sanitize_email( $raw['customer_email'] ) : '';
		$billed_total_price = array_key_exists( 'billed_total_price', $raw ) ? $this->sanitize_base_price( $raw['billed_total_price'] ) : '';
		$status             = isset( $raw['status'] ) ? $this->sanitize_status( (string) $raw['status'] ) : self::STATUS_CONFIRMED;
		$note               = isset( $raw['note'] ) ? wp_kses_post( (string) $raw['note'] ) : '';
		$internal_note      = isset( $raw['internal_note'] ) ? wp_kses_post( (string) $raw['internal_note'] ) : '';
		$is_staff_preferred = isset( $raw['is_staff_preferred'] ) ? '1' : '';
		$author_id          = isset( $raw['author_id'] ) ? absint( $raw['author_id'] ) : 0;
		$attachment_ids     = isset( $raw['attachment_ids'] ) ? $this->normalize_attachment_ids( $raw['attachment_ids'] ) : array();
		// 予約人数。送信されていれば1以上の整数にし、未送信なら null にする（上限クランプは保存時に行う）。
		// #394 レビュー対応（項目6）: 「未送信」と「1を送信」を区別できるよう、未送信時は null を返す
		// （save_post() 側で保存済みの人数へフォールバックする多層防御のため。通常の画面では人数欄が
		// 必ず送信されるため通常は発火しない）。
		$guests = isset( $raw['guests'] ) ? max( 1, (int) $raw['guests'] ) : null;

		return array(
			'date'                 => $date,
			'start_time'           => $start_time,
			'end_time'             => $end_time,
			'resource_id'          => $resource_id,
			'service_id'           => $service_id,
			'service_id_select'    => $service_id_select,
			'allow_service_change' => $allow_service_change,
			'customer'             => $customer,
			'attendee_name'        => $attendee_name,
			'has_attendee_name'    => $has_attendee_name,
			'customer_tel'         => $customer_tel,
			'customer_email'       => $customer_email,
			'billed_total_price'   => $billed_total_price,
			'status'               => $status,
			'note'                 => $note,
			'internal_note'        => $internal_note,
			'is_staff_preferred'   => $is_staff_preferred,
			'author_id'            => $author_id,
			'attachment_ids'       => $attachment_ids,
			'guests'               => $guests,
		);
	}

	/**
	 * Combine date and time into a site timezone datetime string.
	 *
	 * @param string $date Date (Y-m-d).
	 * @param string $time Time (H:i).
	 * @return string
	 */
	private function combine_datetime( string $date, string $time ): string {
		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', "{$date} {$time}", $timezone );

		if ( ! $datetime instanceof DateTimeImmutable ) {
			return '';
		}

		return $datetime->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Update or delete meta value.
	 *
	 * @param int        $post_id Post ID.
	 * @param string     $meta_key Meta key.
	 * @param string|int $value Value.
	 */
	private function update_meta_value( int $post_id, string $meta_key, $value ): void {
		if ( '' === $value || 0 === $value ) {
			delete_post_meta( $post_id, $meta_key );
			return;
		}

		update_post_meta( $post_id, $meta_key, $value );
	}

	/**
	 * Update or delete meta value (0 is a valid value).
	 *
	 * @param int           $post_id  Post ID.
	 * @param string        $meta_key Meta key.
	 * @param string|int|'' $value    Value.
	 */
	private function update_meta_value_allow_zero( int $post_id, string $meta_key, $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
			return;
		}

		update_post_meta( $post_id, $meta_key, $value );
	}

	/**
	 * Update attachment IDs for booking.
	 * 予約の添付画像IDを更新する。
	 *
	 * @param int        $post_id Post ID.
	 * @param array<int> $ids     Attachment IDs.
	 */
	private function update_attachment_meta( int $post_id, array $ids ): void {
		if ( empty( $ids ) ) {
			delete_post_meta( $post_id, self::META_ATTACHMENTS );
			return;
		}

		// Store attachment IDs as an array for safe retrieval.
		// 添付画像IDは配列で保存して安全に取得する.
		update_post_meta( $post_id, self::META_ATTACHMENTS, $ids );
	}

	/**
	 * Normalize attachment IDs from stored meta or input string.
	 * 保存値や入力値から添付画像IDを正規化する。
	 *
	 * @param mixed $raw Raw value.
	 * @return array<int>
	 */
	private function normalize_attachment_ids( $raw ): array {
		$ids = array();

		if ( is_array( $raw ) ) {
			$ids = $raw;
		} elseif ( is_string( $raw ) ) {
			$ids = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		}

		$ids = array_map( 'absint', $ids );
		$ids = array_filter(
			$ids,
			static function ( int $id ): bool {
				return $id > 0;
			}
		);

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Optimize booking attachments on save.
	 * 予約の添付画像を保存時に最適化する。
	 *
	 * @param array<int> $attachment_ids Attachment IDs.
	 */
	private function maybe_optimize_booking_attachments( array $attachment_ids ): void {
		foreach ( $attachment_ids as $attachment_id ) {
			$this->maybe_convert_attachment_to_jpeg( $attachment_id );
		}
	}

	/**
	 * Convert booking attachment to JPEG (max 2000px) when needed.
	 * 必要に応じて予約添付画像をJPEGへ変換し、長辺2000pxに調整する。
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function maybe_convert_attachment_to_jpeg( int $attachment_id ): void {
		if ( ! get_post_meta( $attachment_id, self::META_ATTACHMENT_UPLOAD_FLAG, true ) ) {
			return;
		}

		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return;
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return;
		}

		$size = $editor->get_size();
		if ( ! is_array( $size ) || empty( $size['width'] ) || empty( $size['height'] ) ) {
			return;
		}

		$width         = (int) $size['width'];
		$height        = (int) $size['height'];
		$max_edge      = 2000;
		$mime_type     = (string) get_post_mime_type( $attachment_id );
		$needs_convert = ! in_array( $mime_type, array( 'image/jpeg', 'image/jpg' ), true );
		$needs_resize  = $width > $max_edge || $height > $max_edge;

		if ( ! $needs_convert && ! $needs_resize ) {
			return;
		}

		$editor->set_quality( 50 );
		if ( $needs_resize ) {
			$resize_result = $editor->resize( $max_edge, $max_edge, false );
			if ( is_wp_error( $resize_result ) ) {
				return;
			}
		}

		$path_info = pathinfo( $file );
		if ( empty( $path_info['dirname'] ) || empty( $path_info['filename'] ) ) {
			return;
		}

		$target_file = $needs_convert
			? $path_info['dirname'] . '/' . $path_info['filename'] . '.jpg'
			: $file;

		$saved = $editor->save( $target_file, 'image/jpeg' );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			return;
		}

		if ( $needs_convert && $target_file !== $file ) {
			update_attached_file( $attachment_id, $target_file );
			wp_update_post(
				array(
					'ID'             => $attachment_id,
					'post_mime_type' => 'image/jpeg',
				)
			);
			wp_delete_file( $file );
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}
		$metadata['width']  = isset( $saved['width'] ) ? (int) $saved['width'] : $width;
		$metadata['height'] = isset( $saved['height'] ) ? (int) $saved['height'] : $height;
		$filesize           = filesize( $target_file );
		if ( false !== $filesize ) {
			$metadata['filesize'] = (int) $filesize;
		}
		if ( $needs_convert ) {
			$metadata['file'] = _wp_relative_upload_path( $target_file );
		}

		wp_update_attachment_metadata( $attachment_id, $metadata );
	}

	/**
	 * Sanitize service base price input.
	 *
	 * @param mixed $raw Raw value.
	 * @return int|string
	 */
	private function sanitize_base_price( $raw ) {
		if ( null === $raw ) {
			return '';
		}

		$raw = sanitize_text_field( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		if ( ! is_numeric( $raw ) ) {
			return '';
		}

		return max( 0, (int) $raw );
	}

	/**
	 * Retrieve tax settings (enabled/rate).
	 *
	 * @return array{enabled:bool,rate:float}
	 */
	private function get_tax_settings(): array {
		return array(
			'enabled' => true,
			'rate'    => 0.0,
		);
	}

	/**
	 * Determine if staff already has another booking overlapping the slot.
	 *
	 * @param int    $post_id   Current booking post ID.
	 * @param int    $staff_id  Staff post ID.
	 * @param string $start_at  Slot start (Y-m-d H:i:s).
	 * @param string $end_at    Slot end (Y-m-d H:i:s).
	 * @return bool
	 */
	protected function has_staff_conflict( int $post_id, int $staff_id, string $start_at, string $end_at ): bool {
		if ( $staff_id <= 0 || '' === $start_at ) {
			return false;
		}

		if ( '' === $end_at ) {
			$end_at = $start_at;
		}

		// 同一スタッフの重複予約があるかを、現在の予約を除外してチェックする.
		$query = new WP_Query(
			array(
				'post_type'      => Booking_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish' ),
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'post__not_in'   => array( $post_id ),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'     => self::META_RESOURCE_ID,
						'value'   => $staff_id,
						'compare' => '=',
					),
					array(
						'key'     => self::META_STATUS,
						'value'   => array( self::STATUS_CONFIRMED, self::STATUS_PENDING ),
						'compare' => 'IN',
					),
					array(
						// 既存の予約開始が、現在の予約終了より前なら時間帯が重なる可能性がある.
						'key'     => self::META_DATE_START,
						'value'   => $end_at,
						'compare' => '<',
						'type'    => 'DATETIME',
					),
					array(
						'relation' => 'OR',
						array(
							// 既存の総終了時刻が、現在の予約開始より後なら時間帯が重なる.
							'key'     => self::META_TOTAL_END,
							'value'   => $start_at,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
						array(
							// 総終了がなければ通常の終了時刻で判定する.
							'key'     => self::META_DATE_END,
							'value'   => $start_at,
							'compare' => '>',
							'type'    => 'DATETIME',
						),
					),
				),
			)
		);

		return $query->have_posts();
	}

	/**
	 * 予約投稿に保存されている料金区分（価格ティア）の内訳を取得する（#394 レビュー対応・項目4）。
	 *
	 * 「料金区分が定義されているか」の判定式（`Price_Tiers::normalize_guest_tiers()` +
	 * `get_post_meta( $post_id, self::META_GUEST_TIERS, true )`）が Ajax・保存・料金再計算の
	 * 複数箇所に写経されないよう、ここに集約する。
	 *
	 * @param int $post_id 予約投稿ID。
	 * @return array<int, array{label:string,price:int,count:int}> 正規化済みの内訳配列（未定義なら空配列）。
	 */
	private function get_saved_guest_tiers( int $post_id ): array {
		return Price_Tiers::normalize_guest_tiers( get_post_meta( $post_id, self::META_GUEST_TIERS, true ) );
	}

	/**
	 * この予約が料金区分（価格ティア）の内訳を保存済みかどうかを判定する（#394 レビュー対応・項目4）。
	 *
	 * 料金区分が定義されている予約は、人数編集UIの代わりに内訳表示のみになる（編集不可）。
	 *
	 * @param int $post_id 予約投稿ID。
	 * @return bool 料金区分の内訳が1件以上保存されていれば true。
	 */
	private function has_saved_guest_tiers( int $post_id ): bool {
		return ! empty( $this->get_saved_guest_tiers( $post_id ) );
	}

	/**
	 * 担当入力欄向けに保存と同じ占有終了・警告条件を解決する。
	 *
	 * @param int    $post_id    予約ID。
	 * @param string $start      入力した開始。
	 * @param string $end        入力したサービス終了。
	 * @param int    $service_id 入力したメニュー。
	 * @param int    $guests     入力した人数。
	 * @param string $status     入力した状態。
	 * @return array{ids: array<int>, buffer_ids: array<int>, warning_ids: array<int>} 競合する担当と、そのうち警告だけで保存できる担当。
	 */
	protected function get_staff_conflict_preview( int $post_id, string $start, string $end, int $service_id, int $guests, string $status ): array {
		$occupancy                = $this->resolve_occupancy( $post_id, $start, $end, $service_id );
		$conflicts                = Staff_Conflict_Detector::get_admin_conflicts( $post_id, $occupancy['start'], $occupancy['end'], $occupancy['total_end'], $service_id, $guests );
		$conflicts['warning_ids'] = array();
		$overlap_allowed          = Staff_Conflict_Detector::is_staff_overlap_allowed_in_admin();
		$saved_resource           = (int) get_post_meta( $post_id, self::META_RESOURCE_ID, true );
		$unchanged                = ! $occupancy['is_new'] && ! $occupancy['time_changed']
			&& (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) === $service_id
			&& max( 1, (int) get_post_meta( $post_id, self::META_GUESTS, true ) ) === max( 1, $guests )
			&& (string) get_post_meta( $post_id, self::META_STATUS, true ) === $status;
		foreach ( $conflicts['ids'] as $resource ) {
			if ( $overlap_allowed || ( $unchanged && $resource === $saved_resource && ! in_array( $resource, $conflicts['service_time_conflict_ids'], true ) ) ) {
				$conflicts['warning_ids'][] = $resource;
			}
		}
		// 警告だけで保存できるかの判定にだけ使い、画面へは渡さない。
		unset( $conflicts['service_time_conflict_ids'] );
		return $conflicts;
	}

	/**
	 * プルダウンで実際に隠される選択肢の数を数える（#446）。
	 *
	 * 除外一覧（$conflict_staff_ids）に含まれていても、選択肢として存在しない（既に削除・非公開等の
	 * リソース）IDや、現在選択中のIDは実際には隠れない（選択中のスタッフは常に表示される）。
	 * 注記（vkbm-booking-resource-description）の表示・非表示は「実際にプルダウンから消える選択肢が
	 * 1件以上あるか」で判定するため、この3条件（除外対象・選択肢として存在・非選択中）をすべて
	 * 満たす件数のみを数える。PHP初期描画・JS再判定（Ajax・担当変更）の両方で同じ考え方を使う。
	 *
	 * @param array<int, int> $conflict_staff_ids   除外すべきスタッフID一覧（get_staff_conflict_preview() の ids）。
	 * @param array<int, int> $resource_option_ids  プルダウンの選択肢として実際に存在するリソースID一覧。
	 * @param int             $selected_resource_id 現在選択中のリソースID（0は未選択）。
	 * @return int 実際に隠される選択肢の数。
	 */
	public static function count_hidden_resource_options( array $conflict_staff_ids, array $resource_option_ids, int $selected_resource_id ): int {
		$conflict_staff_ids  = array_unique( array_map( 'intval', $conflict_staff_ids ) );
		$resource_option_ids = array_map( 'intval', $resource_option_ids );

		$hidden = array_filter(
			$conflict_staff_ids,
			static function ( int $staff_id ) use ( $resource_option_ids, $selected_resource_id ): bool {
				return $staff_id !== $selected_resource_id && in_array( $staff_id, $resource_option_ids, true );
			}
		);

		return count( $hidden );
	}

	/**
	 * 選択中の担当者が、除外一覧に含まれているかどうかを判定する（#446）。
	 *
	 * 除外一覧（$conflict_staff_ids）は get_staff_conflict_preview() の ids で、この日時・メニュー・
	 * 人数では担当できない担当者の一覧を表す。選択中のIDがこの一覧に含まれる場合、その担当者は
	 * 選択されたまま「担当できない」状態になっているため、プルダウン直下の警告
	 * （vkbm-booking-resource-conflict-warning）を表示する。未選択（0）のときは判定対象外とし、
	 * 常に false を返す（担当未定は別の保存時チェック（set_staff_required_notice）が扱うため）。
	 * PHP初期描画・JS再判定（Ajax・担当変更）の両方で同じ考え方を使う。
	 *
	 * #446 安藤さんレビュー対応: 選択中IDが、選択肢として実際に存在する（$resource_option_ids に
	 * 含まれる）ことも条件に加える。保存済みの担当が削除・非公開等でプルダウンの選択肢から
	 * 消えている場合、ブラウザは一致する <option> が無いため実際には先頭（未選択）が選択された
	 * 状態で表示される。この関数への引数（$selected_resource_id）は保存済みメタの値をそのまま
	 * 渡す設計のため、この条件が無いと「表示上は未選択なのに警告は出る」という食い違いが起き、
	 * JS の初期化（updateStaffOptions）が走った直後に警告が消える一瞬のちらつきが発生していた。
	 * 除外の注記（count_hidden_resource_options）と同じ $resource_option_ids を渡すことで、
	 * 「選択肢として存在するか」の判定基準を両者で揃える。
	 *
	 * @param int             $selected_resource_id 現在選択中のリソースID（0は未選択）。
	 * @param array<int, int> $conflict_staff_ids    除外すべきスタッフID一覧（get_staff_conflict_preview() の ids）。
	 * @param array<int, int> $resource_option_ids   プルダウンの選択肢として実際に存在するリソースID一覧。
	 * @return bool 選択中の担当者がこの日時を担当できない状態なら true。
	 */
	public static function is_selected_resource_conflicting( int $selected_resource_id, array $conflict_staff_ids, array $resource_option_ids ): bool {
		if ( $selected_resource_id <= 0 ) {
			return false;
		}

		$resource_option_ids = array_map( 'intval', $resource_option_ids );
		if ( ! in_array( $selected_resource_id, $resource_option_ids, true ) ) {
			return false;
		}

		$conflict_staff_ids = array_map( 'intval', $conflict_staff_ids );

		return in_array( $selected_resource_id, $conflict_staff_ids, true );
	}

	/**
	 * 指定ステータスが、担当スタッフの競合チェック・競合警告の対象かどうかを判定する（#446 安藤さんレビュー対応）。
	 *
	 * キャンセル・無断キャンセルの予約は枠を消費しないため、save_post() の保存時チェック
	 * （担当スタッフの競合判定）は元々この2ステータスを対象外にしていた。今回追加した
	 * プルダウン直下の警告（vkbm-booking-resource-conflict-warning）もこの判定を使わずに
	 * 実装したため、キャンセル・無断キャンセルの予約を開くと「保存できない」という赤い警告が
	 * 誤って表示される不具合があった（実際には競合チェック自体が行われないため保存できる）。
	 * この判定を1箇所にまとめ、save_post() の保存時チェック・PHP初期描画の警告表示・
	 * JS再判定（ステータス変更時）のすべてが同じ基準を使うようにする。
	 *
	 * @param string $status 予約ステータス（STATUS_* 定数のいずれか）。
	 * @return bool 担当スタッフの競合チェック・競合警告の対象なら true。
	 */
	public static function is_staff_check_target_status( string $status ): bool {
		return Staff_Conflict_Detector::is_staff_check_target_status( $status );
	}

	/**
	 * 担当の競合について、保存可否とバッファを含む案内文を組み立てる。
	 *
	 * @param int    $post_id         予約ID。
	 * @param int    $staff_id        選択した担当ID。
	 * @param string $notice_type     通知種別。
	 * @param bool   $includes_buffer バッファを含む判定か。
	 * @return string 通知文。
	 */
	private function get_staff_conflict_message( int $post_id, int $staff_id, string $notice_type, bool $includes_buffer ): string {
		$label = vkbm_get_base_resource_label_singular();
		$name  = $staff_id > 0 ? (string) get_the_title( $staff_id ) : '';

		if ( self::ADMIN_NOTICE_TYPE_WARNING !== $notice_type ) {
			$message = Staff_Conflict_Detector::get_staff_conflict_error_message( $staff_id );
		} elseif ( '' !== $name ) {
			$message = sprintf(
				/* translators: 1: resource label, 2: resource name */
				__( 'This %1$s (%2$s) has another reservation for the same time slot.', 'vk-booking-manager' ),
				$label,
				$name
			);
		} else {
			$message = sprintf(
				/* translators: %s: resource label */
				__( 'This %1$s has other reservations for the same time slot.', 'vk-booking-manager' ),
				$label
			);
		}

		if ( self::ADMIN_NOTICE_TYPE_ERROR === $notice_type && \VKBookingManager\Tickets\Ticket_Staff_Booking::is_ticket_booking( $post_id, \VKBookingManager\Tickets\Ticket_Staff_Booking::requested_menu( $post_id ) ) ) {
			$message = __( 'The selected staff is not available.', 'vk-booking-manager' );
		}

		return $message . ( $includes_buffer ? ' ' . Staff_Conflict_Detector::get_buffer_check_message() : '' );
	}

	/**
	 * 入力人数が1スタッフあたりの上限を超えたため保存を中断した旨の管理通知を登録する。
	 *
	 * @param int $post_id      予約投稿ID。
	 * @param int $max_capacity 1スタッフあたりの最大受付数。
	 */
	private function set_guests_exceeded_notice( int $post_id, int $max_capacity ): void {
		$message = sprintf(
			/* translators: 1: resource label, 2: maximum number of guests per resource. */
			__( 'The number of guests per %1$s exceeds the maximum (%2$d), so the reservation was not saved.', 'vk-booking-manager' ),
			vkbm_get_base_resource_label_singular(),
			max( 1, $max_capacity )
		);
		if ( \VKBookingManager\Tickets\Ticket_Staff_Booking::is_ticket_booking( $post_id, \VKBookingManager\Tickets\Ticket_Staff_Booking::requested_menu( $post_id ) ) ) {
			/* translators: 1: resource label, 2: maximum guests. */
			$message = sprintf( __( 'The number of guests per %1$s exceeds the maximum (%2$d).', 'vk-booking-manager' ), vkbm_get_base_resource_label_singular(), max( 1, $max_capacity ) );
		}

		if ( ! \VKBookingManager\Tickets\Ticket_Staff_Booking::is_ticket_booking( $post_id, \VKBookingManager\Tickets\Ticket_Staff_Booking::requested_menu( $post_id ) ) ) {
			$message .= ' ' . __( 'Please reduce the number of guests and save again.', 'vk-booking-manager' );
		}

		$this->push_admin_notice( $post_id, $message, self::ADMIN_NOTICE_TYPE_ERROR, true, 'guests_exceeded' );
	}

	/**
	 * 担当スタッフが1人も割り当てられていないため保存を中断した旨の管理通知を登録する。
	 *
	 * @param int $post_id 予約投稿ID。
	 */
	private function set_staff_required_notice( int $post_id ): void {
		$message = Staff_Conflict_Detector::get_staff_required_message();

		$this->push_admin_notice( $post_id, $message, self::ADMIN_NOTICE_TYPE_ERROR, true, 'staff_required' );
	}

	/**
	 * 管理通知を1件、保存後のリダイレクト先で表示できるよう transient へ積む。
	 * 同一リクエストで複数回呼ばれた場合は既存の通知に追記し、すべて表示できるようにする。
	 *
	 * Queue one admin notice into a transient so it can be shown after the post-save redirect.
	 * When called multiple times in the same request, append to the existing notices so all are shown.
	 *
	 * @param int    $post_id 予約投稿ID。
	 * @param string $message 表示メッセージ。
	 * @param string $type    通知種別（error / warning）。
	 * @param bool   $rejected 保存を拒否した通知か。
	 * @param string $code 理由の固定コード。
	 */
	private function push_admin_notice( int $post_id, string $message, string $type, bool $rejected = false, string $code = '' ): void {
		// 入力を保持した拒否だけに状態説明を加え、通常予約の通知を変えない。
		if ( $rejected && self::ADMIN_NOTICE_TYPE_ERROR === $type && \VKBookingManager\Tickets\Ticket_Staff_Booking::is_ticket_booking( $post_id, \VKBookingManager\Tickets\Ticket_Staff_Booking::requested_menu( $post_id ) ) ) {
			$message = \VKBookingManager\Tickets\Ticket_Staff_Booking::rejection_message( $post_id, $message, $code );
			if ( wp_doing_ajax() ) {
				wp_die( esc_html( $message ) );
			}
		}
		$user_id = get_current_user_id();
		$key     = self::ADMIN_NOTICE_TRANSIENT_PREFIX . $user_id . '_' . $post_id;

		// 既存の通知を読み込み、リスト形式へ正規化する（旧来の単一形式にも後方互換で対応）。
		$existing = get_transient( $key );
		$notices  = array();
		if ( is_array( $existing ) && isset( $existing['notices'] ) && is_array( $existing['notices'] ) ) {
			$notices = $existing['notices'];
		} elseif ( is_array( $existing ) && isset( $existing['message'] ) ) {
			$notices[] = array(
				'message' => (string) $existing['message'],
				'type'    => (string) ( $existing['type'] ?? self::ADMIN_NOTICE_TYPE_ERROR ),
			);
		}

		$notices[] = array(
			'message' => $message,
			'type'    => $type,
		);

		set_transient( $key, array( 'notices' => $notices ), 30 );

		// リダイレクト先に通知表示用のクエリを付与する（多重登録は避ける）。
		if ( ! $this->notice_redirect_filter_added ) {
			$this->notice_redirect_filter_added = true;
			add_filter(
				'redirect_post_location',
				static function ( string $location ) use ( $post_id ): string {
					return add_query_arg( self::ADMIN_NOTICE_QUERY_VAR, (string) $post_id, $location );
				}
			);
		}
	}

	/**
	 * Render staff conflict notice on booking edit screen.
	 */
	public function render_staff_conflict_notice(): void {
		if ( empty( $_GET[ self::ADMIN_NOTICE_QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || Booking_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		$post_id = absint( $_GET[ self::ADMIN_NOTICE_QUERY_VAR ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 ) {
			return;
		}

		$user_id = get_current_user_id();
		$key     = self::ADMIN_NOTICE_TRANSIENT_PREFIX . $user_id . '_' . $post_id;
		$payload = get_transient( $key );
		if ( false === $payload ) {
			return;
		}

		\VKBookingManager\Tickets\Ticket_Staff_Booking::suppress_saved_rejection( $post_id );
		delete_transient( $key );

		// 通知をリスト形式へ正規化する（旧来の単一形式にも後方互換で対応）。
		$notices = array();
		if ( is_array( $payload ) && isset( $payload['notices'] ) && is_array( $payload['notices'] ) ) {
			$notices = $payload['notices'];
		} elseif ( is_array( $payload ) && isset( $payload['message'] ) ) {
			$notices[] = array(
				'message' => (string) $payload['message'],
				'type'    => (string) ( $payload['type'] ?? self::ADMIN_NOTICE_TYPE_ERROR ),
			);
		} elseif ( ! is_array( $payload ) ) {
			$notices[] = array(
				'message' => (string) $payload,
				'type'    => self::ADMIN_NOTICE_TYPE_ERROR,
			);
		}

		// 積まれた通知をそれぞれ個別の通知ブロックとして出力する。
		foreach ( $notices as $notice ) {
			$message = is_array( $notice ) ? (string) ( $notice['message'] ?? '' ) : '';
			if ( '' === $message ) {
				continue;
			}
			$type         = is_array( $notice ) ? (string) ( $notice['type'] ?? self::ADMIN_NOTICE_TYPE_ERROR ) : self::ADMIN_NOTICE_TYPE_ERROR;
			$notice_class = self::ADMIN_NOTICE_TYPE_WARNING === $type ? 'notice-warning' : 'notice-error';

			printf(
				'<div class="notice %1$s"><p>%2$s</p></div>',
				esc_attr( $notice_class ),
				esc_html( $message )
			);
		}
	}
	/**
	 * Attempt to update post title if empty.
	 *
	 * @param int     $post_id  Post ID.
	 * @param WP_Post $post     Post.
	 * @param string  $customer Customer name.
	 * @param string  $start    Start datetime string.
	 */
	private function maybe_update_post_title( int $post_id, WP_Post $post, string $customer, string $start ): void {
		if ( ! empty( $post->post_title ) ) {
			return;
		}

		$title_parts = array();

		if ( $customer ) {
			$title_parts[] = $customer;
		}

		if ( $start ) {
			$title_parts[] = $this->format_datetime_admin( $start );
		}

		if ( empty( $title_parts ) ) {
			return;
		}

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => implode( ' / ', $title_parts ),
			)
		);
	}

	/**
	 * Format stored datetime.
	 *
	 * @param string $value Datetime.
	 * @param string $mode  Display mode (datetime|time).
	 * @return string
	 */
	private function format_datetime_admin( string $value, string $mode = 'datetime' ): string {
		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $timezone );

		if ( ! $datetime ) {
			return $value;
		}

		if ( 'time' === $mode ) {
			return $datetime->format( 'H:i' );
		}

		return $datetime->format( 'Y.n.j H:i' );
	}

	/**
	 * 泊の予約のチェックイン日時・チェックアウト日時・泊数・到着予定時刻を管理画面用の行ごとに分ける。
	 *
	 * @param int    $post_id   予約の投稿ID。
	 * @param string $check_in  保存済みのチェックイン日時。
	 * @param string $check_out 保存済みのチェックアウト日時。
	 * @param bool   $short_label 一覧用の短い見出しを使うか。
	 * @return string[] 宿泊日程と、保存されている場合の到着予定時刻。
	 */
	private function format_stay_datetime_admin( int $post_id, string $check_in, string $check_out, bool $short_label = false ): array {
		$stay_summary = sprintf(
			/* translators: 1: Check-in date and time, 2: Check-out date and time, 3: Number of nights (e.g. 1 night). */
			__( 'Check-in %1$s - Check-out %2$s (%3$s)', 'vk-booking-manager' ),
			$this->format_datetime_admin( $check_in ),
			$this->format_datetime_admin( $check_out ),
			Lodging_Booking::format_nights_label( Lodging_Booking::get_booking_nights( $post_id ) )
		);
		// 翻訳文の外で改行できるよう、日程と到着予定時刻を分ける。
		$lines                   = array( $stay_summary );
		$estimated_check_in_time = Lodging_Booking::get_booking_estimated_check_in_time( $post_id );
		if ( '' !== $estimated_check_in_time ) {
			$label = $short_label
				/* translators: %s: 到着予定時刻（HH:MM）。予約一覧の狭い列用の短い表記。 */
				? __( 'Arrival: %s', 'vk-booking-manager' )
				/* translators: %s: 宿泊者の到着予定時刻（HH:MM）。 */
				: __( 'Estimated check-in time: %s', 'vk-booking-manager' );
			$lines[] = sprintf(
				$label,
				$estimated_check_in_time
			);
		}

		return $lines;
	}

	/**
	 * Format stored datetime for form input.
	 *
	 * @param string $value Datetime.
	 * @param string $part  date|time.
	 * @return string
	 */
	private function format_datetime_for_input( string $value, string $part ): string {
		if ( '' === $value ) {
			return '';
		}

		$timezone = wp_timezone();
		$datetime = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $timezone );

		if ( ! $datetime ) {
			return '';
		}

		return 'date' === $part ? $datetime->format( 'Y-m-d' ) : $datetime->format( 'H:i' );
	}

	/**
	 * Sanitize date input.
	 *
	 * @param string $date Date.
	 * @return string
	 */
	private function sanitize_date( string $date ): string {
		$date = sanitize_text_field( $date );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}

		return $date;
	}

	/**
	 * Sanitize time string.
	 *
	 * @param string $time Time.
	 * @return string
	 */
	private function sanitize_time( string $time ): string {
		$time = sanitize_text_field( $time );

		if ( ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
			return '';
		}

		return $time;
	}

	/**
	 * Ensure resource ID is valid.
	 *
	 * @param int $resource_id Resource post ID.
	 * @return int
	 */
	private function sanitize_resource_id( int $resource_id ): int {
		if ( $resource_id <= 0 ) {
			return 0;
		}

		$post = get_post( $resource_id );
		return ( $post && Resource_Post_Type::POST_TYPE === $post->post_type ) ? $resource_id : 0;
	}

	/**
	 * Ensure service menu ID is valid.
	 *
	 * @param int $service_id Service post ID.
	 * @return int
	 */
	private function sanitize_service_id( int $service_id ): int {
		if ( $service_id <= 0 ) {
			return 0;
		}

		$post = get_post( $service_id );
		return ( $post && Service_Menu_Post_Type::POST_TYPE === $post->post_type ) ? $service_id : 0;
	}

	/**
	 * Sanitize booking status.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	private function sanitize_status( string $status ): string {
		$status  = sanitize_key( $status );
		$options = array_keys( $this->get_status_options() );

		return in_array( $status, $options, true ) ? $status : self::STATUS_CONFIRMED;
	}

	/**
	 * 顧客メールアドレスをサニタイズし、形式が不正な場合は空文字を返す.
	 *
	 * sanitize_email() だけでは `foo@` のような不正な形式が通過しうるため、
	 * is_email() による形式検証を併用する。
	 * （src/provider-settings/class-settings-sanitizer.php と同一方針）.
	 *
	 * @param mixed $value 入力値（未指定・空も許容する）.
	 * @return string 妥当なメールアドレス、または空文字.
	 */
	private function sanitize_email( $value ): string {
		// 空値はそのまま空文字として扱う（メール未入力を許容するため）.
		if ( empty( $value ) ) {
			return '';
		}

		// 配列など非スカラー値は (string) キャスト時に警告が出るため空文字として扱う.
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		// まず sanitize_email() で危険な文字を除去する.
		$email = sanitize_email( (string) $value );

		// is_email() で最終的な形式検証を行い、不正なら空文字にする.
		if ( ! is_email( $email ) ) {
			return '';
		}

		return $email;
	}

	/**
	 * Retrieve status labels.
	 *
	 * @return array<string, string>
	 */
	public static function get_status_options(): array {
		return array(
			self::STATUS_CONFIRMED => __( 'Confirmed', 'vk-booking-manager' ),
			self::STATUS_PENDING   => __( 'Pending', 'vk-booking-manager' ),
			self::STATUS_CANCELLED => __( 'Cancelled', 'vk-booking-manager' ),
			self::STATUS_NO_SHOW   => __( 'No-show', 'vk-booking-manager' ),
		);
	}

	/**
	 * Fetch resource posts.
	 *
	 * @return array<int, WP_Post>
	 */
	private function get_resources(): array {
		return get_posts(
			array(
				'post_type'      => Resource_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish' ),
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
	}

	/**
	 * Fetch service menu posts.
	 *
	 * @return array<int, WP_Post>
	 */
	private function get_service_menus(): array {
		$posts = get_posts(
			array(
				'post_type'      => Service_Menu_Post_Type::POST_TYPE,
				'post_status'    => array( 'publish' ),
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);

		return Service_Menu_Post_Type::sort_menus_by_group( $posts );
	}

	/**
	 * Remove default author meta box for booking posts.
	 */
	public function remove_author_meta_box(): void {
		remove_meta_box( 'authordiv', Booking_Post_Type::POST_TYPE, 'side' );
		remove_meta_box( 'authordiv', Booking_Post_Type::POST_TYPE, 'normal' );
		remove_meta_box( 'authordiv', Booking_Post_Type::POST_TYPE, 'advanced' );
	}

	/**
	 * 匿名化済みの予約の編集画面の上部に出す注記を出力する（issue #870）。
	 *
	 * 消去済みの欄名は、匿名化の対象の定義（Booking_Anonymizer::get_meta_fields()）から作る。
	 *
	 * @param int $post_id 予約の投稿ID。
	 */
	private function render_anonymized_notice( int $post_id ): void {
		$anonymized_at      = Booking_Anonymizer::get_anonymized_at( $post_id );
		$date_label         = '' !== $anonymized_at ? get_date_from_gmt( $anonymized_at, 'Y.n.j H:i' ) : '';
		$anonymized_by      = Booking_Anonymizer::get_anonymized_by( $post_id );
		$anonymized_message = '';
		if ( Booking_Anonymizer::ANONYMIZED_BY_BULK === $anonymized_by ) {
			/* translators: %s: Date and time when the personal data was anonymized. */
			$anonymized_message = sprintf( __( 'The personal data of this reservation was anonymized on %s by the bulk action on the reservation list.', 'vk-booking-manager' ), $date_label );
		} elseif ( Booking_Anonymizer::ANONYMIZED_BY_PRIVACY_REQUEST === $anonymized_by ) {
			/* translators: %s: Date and time when the personal data was anonymized. */
			$anonymized_message = sprintf( __( 'The personal data of this reservation was anonymized on %s by a personal data erasure request.', 'vk-booking-manager' ), $date_label );
		} elseif ( Booking_Anonymizer::ANONYMIZED_BY_USER_DELETION === $anonymized_by ) {
			/* translators: %s: Date and time when the personal data was anonymized. */
			$anonymized_message = sprintf( __( "The personal data of this reservation was anonymized on %s because the reserver's user account was deleted.", 'vk-booking-manager' ), $date_label );
		} elseif ( Booking_Anonymizer::ANONYMIZED_BY_AUTO === $anonymized_by ) {
			/* translators: %s: Date and time when the personal data was anonymized. */
			$anonymized_message = sprintf( __( 'The personal data of this reservation was anonymized on %s by the automatic anonymization setting.', 'vk-booking-manager' ), $date_label );
		} else {
			/* translators: %s: Date and time when the personal data was anonymized. */
			$anonymized_message = sprintf( __( 'The personal data of this reservation was anonymized on %s.', 'vk-booking-manager' ), $date_label );
		}
		?>
		<div class="notice notice-info inline">
			<p>
				<?php
				echo esc_html( $anonymized_message );
				echo ' ';
				echo esc_html(
					sprintf(
						/* translators: %s: Names of the fields that were cleared, e.g. "customer name, telephone number". */
						__( '%s have been cleared and cannot be restored.', 'vk-booking-manager' ),
						Booking_Anonymizer::get_field_labels_text()
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * 予約時の入力項目（#1147）の回答の行を出力する（「メモ」の行の直前）。
	 *
	 * 予約に保存した記録の項目を回答した時点の項目名で並べ、記録に無い今の設定の項目を空欄で足す
	 * （Booking_Custom_Fields::merge_snapshot_with_definitions()）。匿名化済みの予約は読み取り専用で、今の設定の項目は足さない。
	 *
	 * @param int  $post_id       予約の投稿 ID。
	 * @param bool $is_anonymized 匿名化済みか。
	 */
	private function render_custom_field_rows( int $post_id, bool $is_anonymized ): void {
		$snapshot = \VKBookingManager\Common\Booking_Custom_Fields::get_booking_snapshot( $post_id );
		if ( $is_anonymized ) {
			foreach ( $snapshot as $row ) {
				$this->render_readonly_row( $row['label'], $row['value'], true );
			}
			return;
		}

		$rows = \VKBookingManager\Common\Booking_Custom_Fields::merge_snapshot_with_definitions( $snapshot, \VKBookingManager\Common\Booking_Custom_Fields::get_definitions_for_menu( (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) ) );
		foreach ( $rows as $row ) {
			$field_id   = 'vkbm-booking-custom-field-' . $row['id'];
			$field_name = 'vkbm_booking[custom_fields][' . $row['id'] . ']';
			$max_length = \VKBookingManager\Common\Booking_Custom_Fields::get_max_length( $row['type'] );
			?>
			<tr>
				<th scope="row" class="vkbm-booking-meta__user-label"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $row['label'] ); ?></label></th>
				<td>
					<?php if ( \VKBookingManager\Common\Booking_Custom_Fields::TYPE_TEXTAREA === $row['type'] ) : ?>
						<textarea id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $field_name ); ?>" rows="3" class="large-text" maxlength="<?php echo esc_attr( (string) $max_length ); ?>"><?php echo esc_textarea( $row['value'] ); ?></textarea>
					<?php else : ?>
						<input type="<?php echo esc_attr( \VKBookingManager\Common\Booking_Custom_Fields::TYPE_NUMBER === $row['type'] && ( '' === $row['value'] || \VKBookingManager\Common\Booking_Custom_Fields::is_valid_number( $row['value'] ) ) ? 'number' : 'text' ); ?>" <?php echo \VKBookingManager\Common\Booking_Custom_Fields::TYPE_NUMBER === $row['type'] ? 'step="any"' : ''; ?> id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $field_name ); ?>" value="<?php echo esc_attr( $row['value'] ); ?>" class="regular-text" maxlength="<?php echo esc_attr( (string) $max_length ); ?>" />
					<?php endif; ?>
				</td>
			</tr>
			<?php
		}
	}

	/**
	 * 予約の編集画面から送られた、予約時の入力項目の回答を保存する。
	 *
	 * 記録が無い予約で回答がすべて空のときは、空の記録を作らない。
	 *
	 * @param int   $post_id 予約の投稿 ID。
	 * @param mixed $raw     送られた回答（項目 ID => 値）。
	 */
	public static function update_custom_fields_meta( int $post_id, $raw ): void {
		$snapshot = \VKBookingManager\Common\Booking_Custom_Fields::get_booking_snapshot( $post_id );
		$updated  = \VKBookingManager\Common\Booking_Custom_Fields::apply_admin_input( $snapshot, \VKBookingManager\Common\Booking_Custom_Fields::get_definitions_for_menu( (int) get_post_meta( $post_id, self::META_SERVICE_ID, true ) ), $raw );
		if ( array() === $snapshot && ! \VKBookingManager\Common\Booking_Custom_Fields::has_any_value( $updated ) ) {
			return;
		}

		update_post_meta( $post_id, \VKBookingManager\Common\Booking_Custom_Fields::META_KEY, wp_slash( $updated ) );
	}

	/**
	 * 個人情報の欄を、編集できない文字だけの1行として出力する（匿名化済みの予約用。issue #870）。
	 *
	 * @param string $label         欄名。
	 * @param string $value         表示する値。空のときは「—」を表示する。
	 * @param bool   $is_user_label 欄名が利用者の設定で決まる（長さが決まらない）か。true のときは見出しを折り返す。
	 */
	private function render_readonly_row( string $label, string $value, bool $is_user_label = false ): void {
		$th_class = $is_user_label ? 'vkbm-booking-meta__user-label' : '';
		?>
		<tr>
			<th scope="row"<?php echo '' !== $th_class ? ' class="' . esc_attr( $th_class ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></th>
			<td><?php echo '' !== $value ? nl2br( esc_html( $value ) ) : '&mdash;'; ?></td>
		</tr>
		<?php
	}

	/**
	 * 予約者欄（現在の予約者の表示と、検索して選び直すパネル）を出力する。
	 *
	 * 初期表示は現在の予約者だけ。変更するときは JavaScript の検索パネルで選び直す
	 * （全ユーザーを並べるプルダウンは使わない）。値は hidden の vkbm_booking[author_id] に持たせる。
	 *
	 * @param WP_Post $post 予約の投稿。
	 */
	private function render_reserver_field( WP_Post $post ): void {
		// issue #870: 匿名化済みの予約は、予約者を選び直せない（選び直すとそのお客様のマイページにまた表示されるため）。
		// 検索・変更の部品（data-vkbm-reserver）を出さず、「匿名化済み」の文字だけを表示する。
		if ( Booking_Anonymizer::is_anonymized( $post->ID ) ) {
			?>
			<div class="vkbm-reserver">
				<div class="vkbm-reserver__current">
					<p class="vkbm-reserver__name"><?php esc_html_e( 'Anonymized', 'vk-booking-manager' ); ?></p>
				</div>
			</div>
			<?php
			return;
		}

		$author_id   = (int) $post->post_author;
		$author_user = $author_id > 0 ? get_userdata( $author_id ) : false;

		// 氏名欄の表示。未設定・削除済みユーザーは専用の文言にする。
		$author_label = __( 'Not set', 'vk-booking-manager' );
		$author_email = '';
		if ( $author_user instanceof WP_User ) {
			$author_label = Reserver_Search::resolve_label( $author_user );
			$author_email = (string) $author_user->user_email;
		} elseif ( $author_id > 0 ) {
			/* translators: %d: user ID */
			$author_label = sprintf( __( 'Unknown user (ID: %d)', 'vk-booking-manager' ), $author_id );
		}

		// ゲスト予約は、会員に紐付いていないあいだ予約者欄に「ゲスト予約」と出す。
		// 後から会員に紐付けても印は残るため、その場合は会員名の下に注記を足す。
		$is_guest_booking = Guest_Booking_Admin::is_guest_booking( $post->ID );
		$author_deleted   = Booking_User_Deletion::has_deleted_author( $post->ID );
		if ( $author_deleted ) {
			$author_label = __( 'Deleted user', 'vk-booking-manager' );
		} elseif ( $is_guest_booking && $author_id <= 0 ) {
			$author_label = __( 'Guest booking (not linked to a member)', 'vk-booking-manager' );
		}

		$change_label = $author_id > 0 ? __( 'Change reserver', 'vk-booking-manager' ) : __( 'Select reserver', 'vk-booking-manager' );
		$can_search   = current_user_can( 'list_users' );
		?>
		<div
			class="vkbm-reserver"
			data-vkbm-reserver
			data-original-id="<?php echo esc_attr( (string) $author_id ); ?>"
			data-original-label="<?php echo esc_attr( $author_label ); ?>"
			data-original-email="<?php echo esc_attr( $author_email ); ?>"
		>
			<input type="hidden" id="vkbm-booking-author" name="vkbm_booking[author_id]" value="<?php echo esc_attr( (string) $author_id ); ?>" data-vkbm-reserver-value />
			<div class="vkbm-reserver__current">
				<p class="vkbm-reserver__name" data-vkbm-reserver-name><?php echo esc_html( $author_label ); ?></p>
				<p class="vkbm-reserver__email" data-vkbm-reserver-email <?php echo '' === $author_email ? 'hidden' : ''; ?>><?php echo esc_html( $author_email ); ?></p>
				<?php if ( $is_guest_booking && $author_id > 0 ) : ?>
					<p class="description vkbm-reserver__guest-note"><?php esc_html_e( 'This booking was made as a guest booking.', 'vk-booking-manager' ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( $author_deleted ) : ?>
				<p class="description">
				<?php
				if ( Booking_Anonymizer::RESULT_ANONYMIZED === Booking_Anonymizer::check_booking_metadata( $post->ID ) ) {
					esc_html_e( 'The user linked to this reservation has been deleted.', 'vk-booking-manager' );
					echo ' ' . wp_kses_post( Booking_User_Deletion::link_list( __( 'To clear the personal data, anonymize this reservation from the reservation list.', 'vk-booking-manager' ) ) );
				} else {
					esc_html_e( 'The user linked to this reservation has been deleted.', 'vk-booking-manager' );
					echo ' ' . esc_html__( 'This reservation no longer appears on any My Page.', 'vk-booking-manager' );
					echo ' ' . esc_html__( 'Contact the customer directly using the phone number or email address on this reservation.', 'vk-booking-manager' );
					echo ' ' . esc_html__( 'If they register again, you can select them as the reserver.', 'vk-booking-manager' );
				}
				?>
				</p>
			<?php endif; ?>
			<div class="vkbm-reserver__actions">
				<?php if ( $can_search ) : ?>
					<button type="button" class="button button-secondary vkbm-reserver__change" hidden aria-expanded="false" aria-controls="vkbm-reserver-panel" data-vkbm-reserver-change data-change-label="<?php echo esc_attr( __( 'Change reserver', 'vk-booking-manager' ) ); ?>" data-select-label="<?php echo esc_attr( __( 'Select reserver', 'vk-booking-manager' ) ); ?>"><?php echo esc_html( $change_label ); ?></button>
				<?php endif; ?>
				<?php if ( $author_id > 0 ) : ?>
					<?php
					$author_url = add_query_arg(
						array(
							'post_type' => Booking_Post_Type::POST_TYPE,
							'author'    => $author_id,
						),
						admin_url( 'edit.php' )
					);
					?>
					<a class="button button-secondary" href="<?php echo esc_url( $author_url ); ?>" data-vkbm-reserver-saved-action>
						<?php esc_html_e( 'List of reservations made by this person', 'vk-booking-manager' ); ?>
					</a>
					<?php if ( $author_user instanceof WP_User && current_user_can( 'edit_user', $author_id ) ) : ?>
						<a class="button button-secondary" href="<?php echo esc_url( get_edit_user_link( $author_id ) ); ?>" data-vkbm-reserver-saved-action>
							<?php esc_html_e( 'Reserver information', 'vk-booking-manager' ); ?>
						</a>
					<?php endif; ?>
				<?php endif; ?>
				<button type="button" class="button button-secondary vkbm-reserver__restore" hidden data-vkbm-reserver-restore><?php esc_html_e( 'Restore original reserver', 'vk-booking-manager' ); ?></button>
			</div>
			<p class="vkbm-reserver__notice" role="status" data-vkbm-reserver-notice></p>
			<?php if ( $can_search ) : ?>
				<div class="vkbm-reserver__panel" id="vkbm-reserver-panel" hidden data-vkbm-reserver-panel>
					<label class="vkbm-reserver__panel-label" for="vkbm-reserver-search"><?php esc_html_e( 'Search users', 'vk-booking-manager' ); ?></label>
					<p class="description" id="vkbm-reserver-search-description"><?php esc_html_e( 'Enter part of a name, furigana, or email address.', 'vk-booking-manager' ); ?></p>
					<div class="vkbm-reserver__search">
						<input type="search" id="vkbm-reserver-search" class="regular-text" autocomplete="off" aria-describedby="vkbm-reserver-search-description" data-vkbm-reserver-input />
						<button type="button" class="button button-secondary" data-vkbm-reserver-search><?php esc_html_e( 'Search', 'vk-booking-manager' ); ?></button>
					</div>
					<p class="vkbm-reserver__status" role="status" data-vkbm-reserver-status><span class="spinner" aria-hidden="true"></span><span data-vkbm-reserver-status-text></span></p>
					<ul class="vkbm-reserver__results" aria-label="<?php echo esc_attr( __( 'Matching users', 'vk-booking-manager' ) ); ?>" data-vkbm-reserver-results></ul>
					<button type="button" class="button button-secondary vkbm-reserver__close" data-vkbm-reserver-close><?php esc_html_e( 'Close', 'vk-booking-manager' ); ?></button>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Validate author ID exists.
	 *
	 * @param int $author_id Author ID.
	 * @return int
	 */
	private function sanitize_author_id( int $author_id ): int {
		if ( $author_id <= 0 ) {
			return 0;
		}

		return get_userdata( $author_id ) ? $author_id : 0;
	}

	/**
	 * Reduce booking upload quality for images.
	 *
	 * @param int    $quality   Default quality.
	 * @param string $mime_type Mime type.
	 * @return int
	 */
	public function filter_booking_upload_quality( int $quality, string $mime_type ): int {
		if ( ! $this->is_booking_upload_request() ) {
			return $quality;
		}

		if ( 'image/jpeg' !== $mime_type && 'image/jpg' !== $mime_type ) {
			return $quality;
		}

		return 50;
	}

	/**
	 * Resize large booking uploads to a maximum 2000px on the long edge.
	 *
	 * @param array<string,mixed> $metadata Attachment metadata.
	 * @param int                 $attachment_id Attachment ID.
	 * @return array<string,mixed>
	 */
	public function filter_booking_attachment_metadata( array $metadata, int $attachment_id ): array {
		if ( ! $this->is_booking_upload_request() ) {
			return $metadata;
		}

		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return $metadata;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return $metadata;
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $metadata;
		}

		$size = $editor->get_size();
		if ( ! is_array( $size ) || empty( $size['width'] ) || empty( $size['height'] ) ) {
			return $metadata;
		}

		$width    = (int) $size['width'];
		$height   = (int) $size['height'];
		$max_edge = 2000;

		$editor->set_quality( 50 );

		if ( $width > $max_edge || $height > $max_edge ) {
			$resize_result = $editor->resize( $max_edge, $max_edge, false );
			if ( is_wp_error( $resize_result ) ) {
				return $metadata;
			}
		}

		$path_info = pathinfo( $file );
		if ( empty( $path_info['dirname'] ) || empty( $path_info['filename'] ) ) {
			return $metadata;
		}

		$jpg_name = $path_info['filename'] . '.jpg';
		// 変換後のファイル名が元のファイルと異なる場合は、同じフォルダーの既存のファイルと重ならない名前にする。
		if ( $path_info['basename'] !== $jpg_name ) {
			$jpg_name = wp_unique_filename( $path_info['dirname'], $jpg_name );
		}
		$jpg_file = $path_info['dirname'] . '/' . $jpg_name;
		$saved    = $editor->save( $jpg_file, 'image/jpeg' );
		if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
			return $metadata;
		}

		if ( $jpg_file !== $file ) {
			update_attached_file( $attachment_id, $jpg_file );
			wp_update_post(
				array(
					'ID'             => $attachment_id,
					'post_mime_type' => 'image/jpeg',
				)
			);
			wp_delete_file( $file );
			$metadata['file'] = _wp_relative_upload_path( $jpg_file );
		}

		$metadata['width']  = isset( $saved['width'] ) ? (int) $saved['width'] : $metadata['width'];
		$metadata['height'] = isset( $saved['height'] ) ? (int) $saved['height'] : $metadata['height'];
		$filesize           = filesize( $jpg_file );
		if ( false !== $filesize ) {
			$metadata['filesize'] = (int) $filesize;
		}

		update_post_meta( $attachment_id, self::META_ATTACHMENT_UPLOAD_FLAG, '1' );

		return $metadata;
	}

	/**
	 * Check whether the current upload is for booking attachments.
	 *
	 * @return bool
	 */
	private function is_booking_upload_request(): bool {
		if ( empty( $_REQUEST['vkbm_booking_upload'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Uploads are validated by core.
			return false;
		}

		if ( '1' !== sanitize_text_field( wp_unslash( $_REQUEST['vkbm_booking_upload'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Uploads are validated by core.
			return false;
		}

		// 予約の投稿に対するアップロードで、かつ予約を管理する権限がある場合だけ予約画面からのアップロードとみなす。
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Uploads are validated by core.
		if ( $post_id <= 0 || Booking_Post_Type::POST_TYPE !== get_post_type( $post_id ) ) {
			return false;
		}

		return current_user_can( Capabilities::MANAGE_RESERVATIONS, $post_id );
	}

	/**
	 * 予約の編集画面からアップロードしたファイルの名前を、ランダムな名前に置き換える。
	 *
	 * 予約の編集画面からの新規アップロードだけが対象で、拡張子はそのまま残す。
	 * すでに保存してあるファイルの名前は変えない。
	 *
	 * @param array<string,mixed> $file アップロードされたファイルの情報（$_FILES の1件分）。
	 * @return array<string,mixed> 名前を置き換えたファイルの情報。対象外ならそのまま返す。
	 */
	public function filter_booking_upload_filename( $file ) {
		if ( ! is_array( $file ) || empty( $file['name'] ) || ! is_string( $file['name'] ) ) {
			return $file;
		}

		if ( ! $this->is_booking_upload_request() ) {
			return $file;
		}

		// 拡張子の無いファイルは種類を判定できず WordPress 側で拒否されるため、名前を変えずに渡す。
		$extension = pathinfo( $file['name'], PATHINFO_EXTENSION );
		if ( '' === $extension ) {
			return $file;
		}

		$file['name'] = bin2hex( random_bytes( intdiv( self::UPLOAD_RANDOM_FILENAME_LENGTH, 2 ) ) ) . '.' . $extension;

		return $file;
	}

	/**
	 * 予約の編集画面からアップロードした添付を、非公開（private）の状態で新規作成する。
	 *
	 * 既存の添付の更新（JPEG 変換後の MIME タイプの更新など）では状態を変えない。
	 *
	 * @param array<string,mixed> $data                保存する添付のデータ。
	 * @param array<string,mixed> $postarr             呼び出し元から渡された添付のデータ。
	 * @param array<string,mixed> $unsanitized_postarr サニタイズ前の添付のデータ。
	 * @param bool                $update              既存の添付の更新なら true。
	 * @return array<string,mixed> 保存する添付のデータ。
	 */
	public function filter_booking_attachment_insert_data( $data, $postarr, $unsanitized_postarr, $update ) {
		if ( $update || ! is_array( $data ) ) {
			return $data;
		}

		if ( ! $this->is_booking_upload_request() ) {
			return $data;
		}

		$data['post_status'] = 'private';

		return $data;
	}

	/**
	 * 更新前にアップロードした履歴画像の添付を、一度だけ非公開（private）へ切り替える。
	 *
	 * 対象は、公開状態が親に従う（inherit）添付のうち、予約の編集画面からアップロードした目印があるもの、
	 * または親が予約の投稿のもの。メディアライブラリから選んだ一般の画像は対象にしない。
	 * ID の小さい順に件数を区切って取り出し、1回のリクエストでは上限回数まで繰り返す。
	 * 最後まで到達し、すべて切り替えられたら option に記録し、以後は何もしない。
	 * 上限で打ち切った場合や、切り替えに失敗した添付があった場合は記録せず、次に管理画面を開いたときに残りを続ける。
	 *
	 * @param int $batch_size 1回の問い合わせで取り出す添付の件数。
	 * @return void
	 */
	public function maybe_make_existing_booking_attachments_private( int $batch_size = self::ATTACHMENTS_PRIVATE_BATCH_SIZE ): void {
		if ( '1' === (string) get_option( self::OPTION_ATTACHMENTS_PRIVATE_DONE ) ) {
			return;
		}

		// Ajax（ハートビートやメディアの一覧取得など）では実行せず、通常の管理画面の表示にだけ負荷を寄せる。
		if ( wp_doing_ajax() ) {
			return;
		}

		$batch_size  = max( 1, $batch_size );
		$last_id     = 0;
		$has_failed  = false;
		$reached_end = false;

		// ID を順に進めながら取り出すため、切り替えに失敗した添付があっても同じ添付を取り出し続けない。
		for ( $batch = 0; $batch < self::ATTACHMENTS_PRIVATE_MAX_BATCHES_PER_REQUEST; $batch++ ) {
			$attachment_ids = $this->get_inherit_booking_attachment_ids( $last_id, $batch_size );
			$fetched_count  = count( $attachment_ids );

			foreach ( $attachment_ids as $attachment_id ) {
				$last_id = $attachment_id;
				$result  = wp_update_post(
					array(
						'ID'          => $attachment_id,
						'post_status' => 'private',
					),
					true
				);
				if ( is_wp_error( $result ) || 0 === $result ) {
					$has_failed = true;
				}
			}

			// 取り出した件数が1回分に満たなければ、対象の最後まで到達している。
			if ( $fetched_count < $batch_size ) {
				$reached_end = true;
				break;
			}
		}

		if ( $reached_end && ! $has_failed ) {
			update_option( self::OPTION_ATTACHMENTS_PRIVATE_DONE, '1', true );
		}
	}

	/**
	 * 非公開へ切り替える対象の履歴画像の添付 ID を、指定した ID より大きいものから順に取り出す。
	 *
	 * 公開状態が親に従う（inherit）添付のうち、予約の編集画面からアップロードした目印があるもの、
	 * または親が予約の投稿のものを対象にする。
	 *
	 * @param int $after_id この ID より大きい添付だけを取り出す。
	 * @param int $limit    取り出す件数の上限。
	 * @return array<int> 添付 ID の配列（ID の小さい順）。
	 */
	private function get_inherit_booking_attachment_ids( int $after_id, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- 「目印のメタがある、または親が予約の投稿」という条件と ID カーソルは投稿 API では表現できない。
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT a.ID FROM {$wpdb->posts} a
				WHERE a.post_type = 'attachment'
					AND a.post_status = 'inherit'
					AND a.ID > %d
					AND (
						EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = a.ID AND m.meta_key = %s )
						OR EXISTS ( SELECT 1 FROM {$wpdb->posts} p WHERE p.ID = a.post_parent AND p.post_type = %s )
					)
				ORDER BY a.ID ASC
				LIMIT %d",
				$after_id,
				self::META_ATTACHMENT_UPLOAD_FLAG,
				Booking_Post_Type::POST_TYPE,
				$limit
			)
		);

		return array_map( 'intval', (array) $ids );
	}
}
