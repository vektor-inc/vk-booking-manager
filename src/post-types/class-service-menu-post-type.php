<?php
/**
 * Registers the Service Menu custom post type.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\PostTypes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Common\Nomination_Min_Guests_Message;
use VKBookingManager\Assets\Common_Styles;
use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\Bookings\Lodging_Booking;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Common\Booking_Price;
use VKBookingManager\Common\Booking_Price_Display;
use VKBookingManager\Common\Lodging_Price_Display;
use VKBookingManager\Common\Price_Tiers;
use VKBookingManager\Common\Reservation_Day;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\Common\Service_Menu_Validator;
use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\ProviderSettings\Industry_Presets;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use VKBookingManager\TermOrder\Term_Order_Manager;
use WP_Post;
use WP_REST_Request;
use function add_action;
use function current_user_can;
use function get_current_screen;
use function get_post;
use function get_term_meta;
use function get_the_terms;
use function absint;
use function wp_attachment_is_image;
use function is_wp_error;
use function register_post_meta;
use function register_rest_field;
use function wp_enqueue_script;
use function wp_enqueue_style;

/**
 * Registers the Service Menu custom post type and related taxonomy.
 */
class Service_Menu_Post_Type {
	public const POST_TYPE                         = 'vkbm_service_menu';
	public const TAXONOMY                          = 'vkbm_service_menu_tag';
	public const TAXONOMY_GROUP                    = 'vkbm_service_menu_group';
	private const TERM_GROUP_DISPLAY_MODE_META_KEY = 'vkbm_menu_group_display_mode';
	private const META_OTHER_CONDITIONS            = '_vkbm_other_conditions';
	private const META_STAFF_IDS                   = '_vkbm_staff_ids';
	/**
	 * 「すべてのリソースが担当できる」フラグのメタキー（#485）。
	 *
	 * true のとき、担当できるリソースは個別選択（META_STAFF_IDS）ではなく
	 * 「公開中の全リソース」になる（今後追加するリソースも自動的に対象）。
	 * 未設定（既定）は false ＝「担当できるリソースを選ぶ」で、従来どおり
	 * META_STAFF_IDS の個別選択を使う。個別選択の配列は「すべて」選択中も
	 * 消さずに保持する（「選ぶ」へ戻したときに以前の選択を復元できるようにするため。
	 * #391・#412 の「親スイッチ OFF 時も子設定を残す」方針と同じ）。
	 * 空配列（未設定）の意味は変えない（「すべて」とは別）。「選ぶ」で個別選択が空のメニューは
	 * 担当できるリソースがいないため、指名の有無に関わらず予約を受け付けない（#1144）。
	 *
	 * Service_Menu_Editor など他クラスからも参照するため public にしている。
	 */
	public const META_STAFF_ALL               = '_vkbm_staff_all';
	public const META_RESERVATION_DAY_TYPE    = '_vkbm_reservation_day_type';
	private const META_DISABLE_NOMINATION_FEE = '_vkbm_disable_nomination_fee';
	// メニュー単位で指名機能を無効化するメタキー（#391）。既定（未設定）は「指名を使う」。
	private const META_DISABLE_NOMINATION = '_vkbm_disable_nomination';
	/** 廃止済みの1予約あたり最大人数。共通検証の削除対象。 */
	public const META_MAX_GUESTS_PER_BOOKING      = '_vkbm_max_guests_per_booking';
	public const META_MAX_CAPACITY                = '_vkbm_max_capacity';
	public const META_MIN_CAPACITY                = '_vkbm_min_capacity';
	public const META_ALLOW_MULTIPLE_GUESTS       = '_vkbm_allow_multiple_guests';
	public const META_GUESTS_COUNT_LABEL          = '_vkbm_guests_count_label';
	public const META_GUESTS_UNIT_LABEL           = '_vkbm_guests_unit_label';
	public const META_BOOKING_GUESTS_COUNT_LABEL  = '_vkbm_booking_guests_count_label';
	public const META_BOOKING_GUESTS_UNIT_LABEL   = '_vkbm_booking_guests_unit_label';
	public const META_EXCLUSIVE_WHEN_BOOKED       = '_vkbm_exclusive_when_booked';
	public const META_EXCLUSIVE_USER_SELECTABLE   = '_vkbm_exclusive_user_selectable';
	public const META_EXCLUSIVE_FEE_PER_PERSON    = '_vkbm_exclusive_fee_per_person';
	public const META_EXCLUSIVE_FEE_EXEMPT_GUESTS = '_vkbm_exclusive_fee_exempt_guests';
	public const META_PRICE_TIERS                 = '_vkbm_price_tiers';

	/**
	 * サブ画像（カード一覧に小さく並べる写真）の添付ID配列のメタキー（#623）。
	 *
	 * メイン画像はアイキャッチ画像のまま。このメタは並び順どおりの添付ID（整数配列）だけを持つ。
	 */
	public const META_GALLERY_IDS = '_vkbm_gallery_ids';

	/**
	 * 予約の単位のメタキー（#570）。
	 *
	 * 「泊」のときだけ BOOKING_UNIT_NIGHT を保存する。時間枠（既定）は保存しない（メタなし）。
	 * Service_Menu_Editor など他クラスからも参照するため public にしている。
	 */
	public const META_BOOKING_UNIT = '_vkbm_booking_unit';

	/**
	 * 時間枠のメニューの料金の単位のメタキー（#1002）。
	 *
	 * 「1ツアーあたり」のときだけ Booking_Price::UNIT_PER_BOOKING を保存する。「1名あたり」（既定）は保存しない（メタなし）。
	 * 宿泊プランの料金の単位（META_NIGHT_PRICE_UNIT）とは別の保存項目で、流用しない。
	 */
	public const META_PRICE_UNIT = '_vkbm_price_unit';
	/** 時間枠メニューの料金をお客様に表示しない設定のメタキー。 */
	public const META_HIDE_PRICE = '_vkbm_hide_price';

	/**
	 * 「1ツアーあたり」のメニューで、規定人数を超えた人数分の追加料金を使うかのメタキー（#1003）。
	 *
	 * 使うときだけ '1' を保存する（使わないときは保存しない）。料金の単位が「1ツアーあたり」のときだけ効く。
	 * 宿泊プランの追加料金（META_NIGHT_EXTRA_GUEST_ENABLED）とは別の保存項目で、流用しない。
	 */
	public const META_EXTRA_GUEST_ENABLED = '_vkbm_extra_guest_enabled';

	/**
	 * 「1ツアーあたり」のメニューで、基本料金に含まれる人数のメタキー（#1003）。
	 *
	 * 1 以上の整数。「1ツアーの最大人数」を超える値は保存時に最大人数に丸める。追加料金を使うときだけ意味を持つ。
	 */
	public const META_INCLUDED_GUESTS = '_vkbm_included_guests';

	/**
	 * 泊単位のプランの料金の単位のメタキー（#572）。
	 *
	 * 「1室1泊あたり」のときだけ NIGHT_PRICE_UNIT_PER_ROOM を保存する。
	 * 「1名1泊あたり」（既定）は保存しない（メタなし）。
	 */
	public const META_NIGHT_PRICE_UNIT = '_vkbm_night_price_unit';

	/**
	 * 「1室1泊あたり」のプランで、規定人数を超えた分の追加料金を使うかのメタキー（#934）。
	 *
	 * 使うときだけ '1' を保存する（使わないときは保存しない）。料金の単位が「1室1泊あたり」のときだけ効く。
	 */
	public const META_NIGHT_EXTRA_GUEST_ENABLED = '_vkbm_night_extra_guest_enabled';

	/**
	 * 「1室1泊あたり」のプランで、基本料金に含まれる人数のメタキー（#934）。
	 *
	 * 1 以上の整数。追加料金を使うときだけ保存する。
	 */
	public const META_NIGHT_INCLUDED_GUESTS = '_vkbm_night_included_guests';

	/**
	 * 泊単位のプランの基本料金のうち、休前日の料金のメタキー（#737）。
	 *
	 * 空欄（未設定）のときは保存しない。未設定の泊は平日の料金（_vkbm_base_price）で計算する。
	 */
	public const META_NIGHT_PRICE_PRE_HOLIDAY = '_vkbm_night_price_pre_holiday';

	/**
	 * 泊単位のプランの基本料金のうち、特定日の料金のメタキー（#737）。
	 *
	 * 空欄（未設定）のときは保存しない。未設定の泊は休前日かどうかの判定へ進む。
	 */
	public const META_NIGHT_PRICE_SPECIAL = '_vkbm_night_price_special';

	/**
	 * 料金の単位「1名1泊あたり」（既定。保存はしない）。
	 */
	public const NIGHT_PRICE_UNIT_PER_GUEST = 'per_guest';

	/**
	 * 料金の単位「1室1泊あたり」の保存値。
	 */
	public const NIGHT_PRICE_UNIT_PER_ROOM = 'per_room';

	/**
	 * チェックイン時刻のメタキー（HH:MM）。未設定は DEFAULT_CHECK_IN_TIME。
	 */
	public const META_CHECK_IN_TIME = '_vkbm_check_in_time';

	/**
	 * チェックアウト時刻（最終宿泊日の翌日の時刻）のメタキー（HH:MM）。未設定は DEFAULT_CHECK_OUT_TIME。
	 */
	public const META_CHECK_OUT_TIME = '_vkbm_check_out_time';

	/**
	 * 最終チェックイン時刻（予約画面で選べるチェックイン予定時刻の終わり）のメタキー（HH:MM）。未設定は空（#1125）。
	 */
	public const META_LATEST_CHECK_IN_TIME = '_vkbm_latest_check_in_time';

	/**
	 * count_night_plans_ignoring_default_latest_check_in_time() で、プランのメタをまとめて読み込む件数。
	 */
	private const LATEST_CHECK_IN_COUNT_BATCH_SIZE = 100;

	/**
	 * 予約の単位「泊」の保存値。
	 */
	public const BOOKING_UNIT_NIGHT = 'night';

	/**
	 * チェックイン時刻の既定値。
	 */
	public const DEFAULT_CHECK_IN_TIME = '15:00';

	/**
	 * チェックアウト時刻の既定値。
	 */
	public const DEFAULT_CHECK_OUT_TIME = '10:00';

	/**
	 * Staff title cache.
	 *
	 * @var array<int, string>
	 */
	private array $staff_title_cache = array();

	/**
	 * Availability service（遅延生成）。
	 *
	 * get_nomination_min_guests_rest_field() が REST レスポンスのメニュー1件ごとに
	 * 呼ばれるため、その都度 `new Availability_Service()`（内部で `new Settings_Repository()`
	 * も生成）していると、予約ブロックの `per_page: 100` 取得で1リクエストあたり最大100個
	 * 生成されてしまう（安藤レビュー指摘）。get_availability_service() で1個だけ生成して
	 * 使い回す。
	 *
	 * @var Availability_Service|null
	 */
	private ?Availability_Service $availability_service = null;

	/**
	 * 公開中リソースIDのリクエスト内キャッシュ（#485）。
	 *
	 * 「すべて」フラグのメニューごとに get_posts() を発行すると、予約ブロックの
	 * REST 取得（メニュー最大100件）で1リクエストあたり最大100回クエリが走るため、
	 * 1リクエスト内では1回だけ取得して使い回す。
	 * 投稿の追加・更新・削除で無効化できるよう、取得時点の
	 * wp_cache_get_last_changed( 'posts' ) を併せて保持し、値が変わっていれば再取得する
	 * （テスト中や同一リクエスト内でリソースを公開した直後でも古い一覧を返さないため）。
	 *
	 * @var array{last_changed: string, ids: array<int>}|null
	 */
	private static ?array $published_resource_ids_cache = null;

	/**
	 * Hook registrations for the post type and taxonomy.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'register_taxonomy' ) );
		add_action( 'init', array( $this, 'register_meta' ) );
		// REST も管理画面と同じ検証を通すため、メタ保存の前後で状態を確保・整形する。
		// リビジョン復元では泊の単日モードを期間へ固定し、不正な単日や逆転した期間は復元前の値を保つ。メタの復元（優先度10）の前後で挟む。
		add_action( 'wp_restore_post_revision', array( $this, 'remember_service_period_before_revision_restore' ), 5, 2 );
		add_action( 'wp_restore_post_revision', array( $this, 'normalize_service_period_after_revision_restore' ), 20, 2 );
		add_filter( 'rest_pre_insert_' . self::POST_TYPE, array( $this, 'remember_menu_meta_before_rest_save' ), 10, 2 );
		add_action( 'rest_after_insert_' . self::POST_TYPE, array( $this, 'normalize_menu_meta_after_rest_save' ), 10, 2 );
		add_filter( 'rest_' . self::POST_TYPE . '_query', array( $this, 'filter_rest_collection_query' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'register_rest_fields' ) );
		// カスタムメタもリビジョンに保存・復元できるよう、対象メタキーを登録する。
		add_filter( 'wp_post_revision_meta_keys', array( $this, 'filter_revision_meta_keys' ), 10, 2 );
		add_filter( 'get_sample_permalink', array( $this, 'filter_sample_permalink' ), 10, 5 );
		add_action( self::TAXONOMY_GROUP . '_add_form_fields', array( $this, 'render_group_term_add_fields' ) );
		add_action( self::TAXONOMY_GROUP . '_edit_form_fields', array( $this, 'render_group_term_edit_fields' ), 10, 2 );
		add_action( 'created_' . self::TAXONOMY_GROUP, array( $this, 'save_group_term_display_mode' ) );
		add_action( 'edited_' . self::TAXONOMY_GROUP, array( $this, 'save_group_term_display_mode' ) );
		add_filter( 'manage_edit-' . self::POST_TYPE . '_columns', array( $this, 'filter_admin_columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_admin_columns' ), 10, 2 );
		add_action( 'quick_edit_custom_box', array( $this, 'render_quick_edit_fields' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_quick_edit_assets' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_quick_edit' ), 20, 3 );
		// クイック編集の保存処理（優先度1）より前に、担当できるリソースの入力を確かめる（#1144）。
		add_action( 'wp_ajax_inline-save', array( $this, 'validate_quick_edit_staff_selection' ), 0 );
	}

	/**
	 * 公開の一覧から外すメニューの meta_query を返す。
	 *
	 * アーカイブ済みと提供期間終了を除く。メニュー一覧（カード）と同じ条件。
	 *
	 * @return array<string, mixed> WP_Query の meta_query。
	 */
	public static function build_public_listing_meta_query(): array {
		return array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'     => '_vkbm_is_archived',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_vkbm_is_archived',
					'value'   => '1',
					'compare' => '!=',
				),
			),
			Service_Period::build_not_ended_meta_query( Service_Period::get_today() ),
		);
	}

	/**
	 * 予約フォームが使う投稿一覧 API から、公開の一覧に出さないメニューを外す。
	 *
	 * アーカイブ済み・提供期間終了に加え、担当できるリソースがいないメニュー（#1144）も外す。
	 * 編集画面用（context=edit）かつメニューを編集できる利用者だけ、外さずに残す。
	 * 投稿 ID を指定した 1 件取得には効かない。
	 *
	 * @param array<string, mixed> $args    WP_Query に渡す引数。
	 * @param WP_REST_Request      $request REST リクエスト。
	 * @return array<string, mixed> 条件を足した引数。
	 */
	public function filter_rest_collection_query( array $args, WP_REST_Request $request ): array {
		if ( $this->should_include_hidden_menus_in_rest_collection( $request ) ) {
			return $args;
		}

		// 担当できるリソースがいないメニューは予約できないため、選択肢に出さない（#1144）。
		$args = self::exclude_unassigned_menus_from_query_args( $args );

		$listing_query = self::build_public_listing_meta_query();
		if ( empty( $args['meta_query'] ) || ! is_array( $args['meta_query'] ) ) {
			$args['meta_query'] = $listing_query;
			return $args;
		}

		$args['meta_query'] = array(
			'relation' => 'AND',
			$args['meta_query'],
			$listing_query,
		);

		return $args;
	}

	/**
	 * 投稿一覧 API に、公開の一覧から外すメニューを残すか。
	 *
	 * @param WP_REST_Request $request REST リクエスト。
	 * @return bool 残すなら true。
	 */
	private function should_include_hidden_menus_in_rest_collection( WP_REST_Request $request ): bool {
		return 'edit' === $request->get_param( 'context' )
			&& current_user_can( Capabilities::MANAGE_SERVICE_MENUS );
	}

	/**
	 * Register the Service Menu custom post type.
	 */
	public function register_post_type(): void {
		if ( post_type_exists( self::POST_TYPE ) ) {
			return;
		}

		// ラベルの組み立て中は取得済みの呼び方を使う。
		$menu_label        = \vkbm_get_custom_base_menu_label();
		$menu_label_plural = \vkbm_get_custom_base_menu_label_plural();

		$labels = array(
			'name'                  => \vkbm_get_admin_menu_label_text(
				__( 'Service Menu', 'vk-booking-manager' ),
				'%s',
				array(),
				true,
				$menu_label_plural
			),
			'singular_name'         => \vkbm_get_admin_menu_label_text(
				__( 'Service Menu', 'vk-booking-manager' ),
				'%s',
				array(),
				false,
				$menu_label
			),
			'menu_name'             => \vkbm_get_admin_menu_label_text(
				__( 'BM Service', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'BM %s', 'vk-booking-manager' ),
				array(),
				true,
				$menu_label_plural
			),
			'name_admin_bar'        => \vkbm_get_admin_menu_label_text(
				__( 'Service Menu', 'vk-booking-manager' ),
				'%s',
				array(),
				false,
				$menu_label
			),
			'add_new'               => \vkbm_get_admin_menu_label_text(
				__( 'New addition', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Add %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'add_new_item'          => \vkbm_get_admin_menu_label_text(
				__( 'Add service', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Add %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'edit_item'             => \vkbm_get_admin_menu_label_text(
				__( 'Edit service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Edit %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'new_item'              => \vkbm_get_admin_menu_label_text(
				__( 'New service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'New %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'view_item'             => \vkbm_get_admin_menu_label_text(
				__( 'Display service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'View %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'search_items'          => \vkbm_get_admin_menu_label_text(
				__( 'Search service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Search %s', 'vk-booking-manager' ),
				array(),
				true,
				$menu_label_plural
			),
			'not_found'             => \vkbm_get_admin_menu_label_text(
				__( 'Service menu not found.', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'No %s found.', 'vk-booking-manager' ),
				array(),
				true,
				$menu_label_plural
			),
			'not_found_in_trash'    => \vkbm_get_admin_menu_label_text(
				__( 'There is no service menu in the trash can.', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'No %s found in Trash.', 'vk-booking-manager' ),
				array(),
				true,
				$menu_label_plural
			),
			'all_items'             => \vkbm_get_admin_menu_label_text(
				__( 'All services', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'All %s', 'vk-booking-manager' ),
				array(),
				true,
				$menu_label_plural
			),
			'archives'              => \vkbm_get_admin_menu_label_text(
				__( 'Service menu archive', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s archives', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'attributes'            => \vkbm_get_admin_menu_label_text(
				__( 'Service menu attributes', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s attributes', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'insert_into_item'      => \vkbm_get_admin_menu_label_text(
				__( 'Insert into service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Insert into %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'uploaded_to_this_item' => \vkbm_get_admin_menu_label_text(
				__( 'Upload to this service menu', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Uploaded to this %s', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
		);

		$args = array(
			'labels'              => $labels,
			'public'              => true,
			'publicly_queryable'  => true,
			'exclude_from_search' => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_admin_bar'   => true,
			'show_in_nav_menus'   => false,
			'show_in_rest'        => true,
			'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields', 'revisions' ),
			'has_archive'         => false,
			'hierarchical'        => false,
			'rewrite'             => false,
			'menu_position'       => 25,
			'menu_icon'           => 'dashicons-clipboard',
			'capabilities'        => $this->get_post_type_capabilities(),
			'map_meta_cap'        => false,
		);

		register_post_type( self::POST_TYPE, $args );
	}

	/**
	 * サービスメニューのサンプルパーマリンクをスラッグ編集可能な形式にする。
	 *
	 * rewrite を無効にした投稿タイプでは WordPress 本体が実際のスラッグを含む
	 * クエリ形式を返すため、ブロックエディターが必要とするプレースホルダーを補う。
	 *
	 * @param mixed        $permalink サンプルパーマリンクとスラッグ。
	 * @param mixed        $post_id   投稿 ID。
	 * @param mixed        $title     上書きする投稿タイトル。
	 * @param mixed        $name      上書きする投稿スラッグ。
	 * @param WP_Post|null $post      投稿オブジェクト。
	 * @return mixed 補正したサンプルパーマリンクと元のスラッグ。
	 */
	public function filter_sample_permalink( $permalink, $post_id, $title, $name, $post = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- フィルターフックのシグネチャに合わせる。
		// フィルターには未検証の値が届くため、対象を安全に判定できない場合は変更しない。
		if ( ! is_array( $permalink ) || ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return $permalink;
		}

		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type || ! is_string( $post_type->query_var ) || '' === $post_type->query_var ) {
			return $permalink;
		}

		// 実際の個別 URL と同じクエリ形式を保ちつつ、スラッグ部分だけを編集用にする。
		$permalink[0] = home_url( '?' . $post_type->query_var . '=%postname%' );

		return $permalink;
	}

	/**
	 * Add custom columns to the admin list table.
	 *
	 * @param array<string, string> $columns Current column definitions.
	 * @return array<string, string>
	 */
	public function filter_admin_columns( array $columns ): array {
		if ( empty( $columns['title'] ) ) {
			return $columns;
		}

		$reordered = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				continue;
			}

			$reordered[ $key ] = $label;

			if ( 'title' !== $key ) {
				continue;
			}

			$reordered['vkbm_price'] = __( 'Fee', 'vk-booking-manager' );
			// Use the configurable duration label from provider settings.
			// 基本設定の所要時間ラベルを使用する。
			// 出力先（列見出し）は vkbm_staff と同じ未エスケープの sink だが、このラベルのエスケープ有無は
			// 今回（#485）のスコープ外のため未エスケープのまま据え置く（安藤レビュー LOW）。
			$reordered['vkbm_duration']             = vkbm_get_duration_label();
			$reordered['vkbm_reservation_deadline'] = __( 'Reservation deadline', 'vk-booking-manager' );
			$reordered['vkbm_buffer_after']         = __( 'Post-service buffer', 'vk-booking-manager' );
			if ( Staff_Editor::is_enabled() ) {
				// スタッフ編集が有効な場合のみ担当リソース列を表示する。見出しは基本設定のリソースラベル（複数形）を使う（#485）。
				// 列見出しは WordPress 本体が未エスケープで出力するため、利用者入力由来のラベルはここでエスケープする。
				$reordered['vkbm_staff'] = esc_html( self::get_available_staff_label() );
			}
			// Use the configurable other conditions label from provider settings.
			// 基本設定のその他条件ラベルを使用する。
			// vkbm_duration と同じく、このラベルも同じ sink だが今回（#485）のスコープ外のため未エスケープのまま据え置く。
			$reordered['vkbm_other_conditions'] = vkbm_get_other_conditions_label();
			// 「提供期間」と「予約可能日」は1つの列にまとめる（列キーは、表示オプションで隠した設定を引き継ぐため従来のまま）。
			// 列見出しは WordPress 本体が未エスケープで出力するため、翻訳文言を個別にエスケープして <br> でつなぐ。
			// 表示オプションのチェックボックスのラベルは WordPress 本体がタグを除去するため、<br> の前に空白を置いて「提供期間 予約可能日」と読めるようにする（見出しでは行末の空白は見えない）。
			$reordered['vkbm_reservation_day_type'] = esc_html__( 'Service period', 'vk-booking-manager' ) . ' <br>' . esc_html__( 'Reservation date', 'vk-booking-manager' );
		}

		return $reordered;
	}

	/**
	 * Render custom admin columns for the list table.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Current post ID.
	 */
	public function render_admin_columns( string $column, int $post_id ): void {
		$price                          = (int) get_post_meta( $post_id, '_vkbm_base_price', true );
		$duration                       = (int) get_post_meta( $post_id, '_vkbm_duration_minutes', true );
		$buffer_meta                    = get_post_meta( $post_id, '_vkbm_buffer_after_minutes', true );
		$buffer_has_value               = '' !== $buffer_meta || metadata_exists( 'post', $post_id, '_vkbm_buffer_after_minutes' );
		$buffer                         = $buffer_has_value ? (int) $buffer_meta : 0;
		$reservation_deadline_meta      = get_post_meta( $post_id, '_vkbm_reservation_deadline_hours', true );
		$reservation_deadline_has_value = '' !== $reservation_deadline_meta || metadata_exists( 'post', $post_id, '_vkbm_reservation_deadline_hours' );
		$reservation_deadline           = $reservation_deadline_has_value ? (int) $reservation_deadline_meta : 0;
		// 個別選択の担当リソース（保存値そのもの）。クイック編集のプリフィルにも使うため、
		// 「すべて」フラグで展開した候補ではなく保存されている個別選択を読む。
		$staff_ids = self::get_selected_staff_ids( $post_id );
		// 「すべてのリソースが担当できる」フラグ（#485）。
		$is_all_staff           = self::is_all_staff_assigned( $post_id );
		$other_conditions       = get_post_meta( $post_id, self::META_OTHER_CONDITIONS, true );
		$other_conditions       = is_string( $other_conditions ) ? $other_conditions : '';
		$reservation_day_type   = (string) get_post_meta( $post_id, self::META_RESERVATION_DAY_TYPE, true );
		$disable_nomination_fee = (string) get_post_meta( $post_id, self::META_DISABLE_NOMINATION_FEE, true );
		// #515: 「料金区分で設定されているメニューか」の判定は、公開側メニューカードと共通の
		// Price_Tiers::is_menu_using_price_tiers() を使う（一覧の料金列・クイック編集の注記の両方で使用）。
		$uses_price_tiers = Price_Tiers::is_menu_using_price_tiers( $post_id );
		// クイック編集の「料金区分を編集」リンク先（編集画面の料金区分欄）。区分で設定されている
		// メニューのみ組み立てる（それ以外は空のまま。JS 側は uses-price-tiers が空なら参照しない）。
		$price_tiers_edit_url = '';
		if ( $uses_price_tiers ) {
			$edit_link = get_edit_post_link( $post_id, 'raw' );
			if ( is_string( $edit_link ) && '' !== $edit_link ) {
				// この値は data 属性として一旦保持し、出力時に render_quick_edit_data_span() の
				// esc_attr() で改めてエスケープする（DB 保存やさらなる加工を経る値と同様、組み立て時は
				// esc_url() ではなく esc_url_raw() を使う。安藤レビュー指摘）。
				$price_tiers_edit_url = esc_url_raw( $edit_link . '#vkbm-price-tiers-field' );
			}
		}

		// クイック編集（service-menu-quick-edit.js）がプリフィルに使う data 属性の値。
		// 各列に同じ span を出力するため、値の組み立てと出力（render_quick_edit_data_span）を1か所にまとめる。
		$quick_edit_data = array(
			'base-price'                 => $price > 0 ? (string) $price : '',
			'duration-minutes'           => $duration > 0 ? (string) $duration : '',
			'buffer-after-minutes'       => $buffer_has_value ? (string) $buffer : '',
			'staff-ids'                  => (string) wp_json_encode( $staff_ids ),
			'staff-all'                  => $is_all_staff ? '1' : '',
			'other-conditions'           => (string) wp_json_encode( $other_conditions ),
			'reservation-deadline-hours' => $reservation_deadline_has_value ? (string) $reservation_deadline : '',
			'reservation-day-type'       => $reservation_day_type,
			'disable-nomination-fee'     => '1' === $disable_nomination_fee ? '1' : '',
			'uses-price-tiers'           => $uses_price_tiers ? '1' : '',
			'price-tiers-edit-url'       => $price_tiers_edit_url,
		);

		switch ( $column ) {
			case 'vkbm_price':
				if ( self::is_price_hidden( $post_id ) ) {
					echo esc_html__( 'Hidden', 'vk-booking-manager' );
					$this->render_quick_edit_data_span( $quick_edit_data );
					break;
				}
				// 日によって料金が変わる泊のプランは、公開側のメニューカードと同じ「¥7,000〜 / 1名・1泊」の表記にする。
				$lodging_price_rows = Lodging_Price_Display::get_menu_price_rows( $post_id );
				if ( array() !== $lodging_price_rows ) {
					$lodging_price_unit = self::get_night_price_unit( $post_id );
					$rows               = array();
					foreach ( $lodging_price_rows as $row ) {
						$price_text = Lodging_Price_Display::format_price_with_unit_html( $row['price'], $row['is_from'], $lodging_price_unit );
						$rows[]     = '' !== $row['label']
							? sprintf( '<li>%1$s: <span class="vkbm-admin-price-tiers-price vkbm-admin-price-tiers-price--unit">%2$s</span></li>', esc_html( $row['label'] ), $price_text )
							: sprintf( '<li><span class="vkbm-admin-price-tiers-price vkbm-admin-price-tiers-price--unit">%s</span></li>', $price_text );
					}
					echo wp_kses_post( '<ul class="vkbm-admin-price-tiers-list">' . implode( '', $rows ) . '</ul>' );
				} elseif ( $uses_price_tiers ) {
					// #515: 料金区分で設定されているメニューは、基本料金の代わりに区分を全件
					// 「区分名: 料金」で縦に表示する（省略しない）。0円の区分も「0」と表示し「—」にはしない。
					$tiers = Price_Tiers::normalize_tiers( get_post_meta( $post_id, self::META_PRICE_TIERS, true ) );
					$rows  = array();
					foreach ( $tiers as $tier ) {
						$rows[] = sprintf(
							'<li>%1$s: <span class="vkbm-admin-price-tiers-price">%2$s</span></li>',
							esc_html( $tier['label'] ),
							esc_html( number_format_i18n( $tier['price'] ) )
						);
					}
					echo '<span class="screen-reader-text">' . esc_html__( 'Price categories', 'vk-booking-manager' ) . '</span>';
					echo wp_kses_post( '<ul class="vkbm-admin-price-tiers-list">' . implode( '', $rows ) . '</ul>' );
				} elseif ( self::is_price_per_booking( $post_id ) && $price > 0 ) {
					// 1ツアーあたりのメニューだけ「¥30,000 / 1ツアー」と単位を付ける（1名あたりは金額だけの表示のまま）。
					echo wp_kses_post( Booking_Price_Display::format_price_with_unit_html( $price ) );
				} else {
					echo esc_html( $price > 0 ? number_format_i18n( $price ) : '—' );
				}
				$this->render_quick_edit_data_span( $quick_edit_data );
				break;

			case 'vkbm_duration':
				echo esc_html(
					$duration > 0
						? sprintf(
							/* translators: %s: minutes. */
							__( '%s minutes', 'vk-booking-manager' ),
							number_format_i18n( $duration )
						)
						: '—'
				);
				$this->render_quick_edit_data_span( $quick_edit_data );
				break;

			case 'vkbm_reservation_deadline':
				$effective_deadline = $reservation_deadline_has_value
					? $reservation_deadline
					: $this->get_provider_reservation_deadline_default();
				echo esc_html(
					sprintf(
						/* translators: %s: hours. */
						__( '%s hours ago', 'vk-booking-manager' ),
						number_format_i18n( $effective_deadline )
					)
				);
				$this->render_quick_edit_data_span( $quick_edit_data );
				break;

			case 'vkbm_buffer_after':
				$effective_buffer = $buffer_has_value ? $buffer : $this->get_provider_buffer_after_default();
				echo esc_html(
					sprintf(
						/* translators: %s: buffer minutes. */
						__( '%s minutes', 'vk-booking-manager' ),
						number_format_i18n( $effective_buffer )
					)
				);
				$this->render_quick_edit_data_span( $quick_edit_data );
				break;

			case 'vkbm_staff':
				if ( ! Staff_Editor::is_enabled() ) {
					return;
				}

				// 「すべて」のメニューは名前を並べず1語で表示する（#485。人数が増えても列が延々と長くならないようにするため）。
				if ( $is_all_staff ) {
					echo esc_html( self::get_all_staff_label() );
					break;
				}

				if ( empty( $staff_ids ) ) {
					echo esc_html( '—' );
					break;
				}

				$staff_posts = get_posts(
					array(
						'post_type'      => Resource_Post_Type::POST_TYPE,
						'post_status'    => array( 'publish' ),
						'posts_per_page' => -1,
						'orderby'        => array(
							'menu_order' => 'ASC',
							'title'      => 'ASC',
						),
						'include'        => $staff_ids,
					)
				);

				$names = array_values(
					array_filter(
						array_map(
							static function ( WP_Post $post ): string {
								return get_the_title( $post );
							},
							array_filter(
								$staff_posts,
								static function ( $post ): bool {
									return $post instanceof WP_Post;
								}
							)
						),
						static function ( string $name ): bool {
							return '' !== $name;
						}
					)
				);

				echo $names ? wp_kses_post( implode( '<br>', array_map( 'esc_html', $names ) ) ) : esc_html( '—' );
				break;

			case 'vkbm_other_conditions':
				if ( '' === $other_conditions ) {
					echo esc_html( '—' );
				} else {
					$excerpt = wp_html_excerpt( wp_strip_all_tags( $other_conditions ), 80, '…' );
					echo esc_html( $excerpt );
				}
				$this->render_quick_edit_data_span( $quick_edit_data );
				break;
			case 'vkbm_reservation_day_type':
				// 上段に提供期間、下段に予約可能日を出す。指定のない側は出さず、両方なければダッシュにする。
				$service_period       = Service_Period::get_period( $post_id );
				$is_single_period     = 'single' === Service_Period::get_mode( $post_id );
				$single_date          = $is_single_period ? Service_Period::format_single_date( $service_period['start'], true ) : '';
				$service_period_label = $is_single_period ? ( '' !== $single_date ? esc_html__( 'Event date', 'vk-booking-manager' ) . ' ' . sprintf( '<span class="vkbm-service-period__date">%s</span>', esc_html( $single_date ) ) : '' ) : Service_Period::format_label_html( $service_period['start'], $service_period['end'] );
				$day_type_label       = $is_single_period || '' === $reservation_day_type ? '' : Reservation_Day::label( $reservation_day_type );

				if ( '' === $service_period_label && '' === $day_type_label ) {
					echo esc_html( '—' );
					break;
				}

				if ( '' !== $service_period_label ) {
					// 開始日と終了日の両方があるときだけ、終了日の直前（区切りの後）で改行して2行に分ける。
					// 片側だけのときは強制改行を入れず、折り返しはブラウザに任せる（「から」「まで」と日付の境目でだけ折れる）。
					// 日付以外の文言（区切り・「から」など）の span や翻訳文言の有無に左右されないよう、最後の日付の要素を目印にする。
					if ( ! $is_single_period && '' !== $service_period['start'] && '' !== $service_period['end'] ) {
						$service_period_label = (string) preg_replace( '#^(.*)(<span class="vkbm-service-period__date">)#us', '$1<br>$2', $service_period_label, 1 );
					}
					// format_label_html() はエスケープ済み。日付の要素（span）と改行だけを許可して出力する。
					// 日付は日本語だと途中で割れないよう1行に収めるが、英語などは空白の位置で折り返せないと列からはみ出す。
					// html の lang ではなく、日付の文言を作る言語（determine_locale()）で判断する（利用者の言語設定とサイトの言語が違っても合う）。
					$period_wrapper_class = 0 === strpos( determine_locale(), 'ja' ) ? 'vkbm-service-period-list vkbm-service-period-list--nowrap' : 'vkbm-service-period-list';
					echo '<span class="' . esc_attr( $period_wrapper_class ) . '">';
					echo wp_kses(
						$service_period_label,
						array(
							'span' => array( 'class' => array() ),
							'br'   => array(),
						)
					);
					echo '</span>';
					// 終了済みは、色だけに頼らず文言でも分かるようにする。
					if ( Service_Period::is_ended( $service_period['end'], Service_Period::get_today() ) ) {
						echo '<br>' . esc_html__( 'Ended', 'vk-booking-manager' );
					}
				}

				if ( '' !== $day_type_label ) {
					if ( '' !== $service_period_label ) {
						echo '<br>';
					}
					// 種別→ラベルの写像は共有ヘルパーに集約している（曜日指定・日付指定にも対応）。
					echo esc_html( $day_type_label );
				}
				break;
		}
	}

	/**
	 * Retrieve the provider's default buffer setting.
	 *
	 * @return int
	 */
	private function get_provider_buffer_after_default(): int {
		static $default = null;

		if ( null !== $default ) {
			return $default;
		}

		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$default    = isset( $settings['provider_service_menu_buffer_after_minutes'] ) ? (int) $settings['provider_service_menu_buffer_after_minutes'] : 0;

		return $default;
	}

	/**
	 * Retrieve the provider's default reservation deadline.
	 *
	 * @return int
	 */
	private function get_provider_reservation_deadline_default(): int {
		static $default = null;

		if ( null !== $default ) {
			return $default;
		}

		$repository = new Settings_Repository();
		$settings   = $repository->get_settings();
		$default    = isset( $settings['provider_reservation_deadline_hours'] ) ? (int) $settings['provider_reservation_deadline_hours'] : 0;

		return $default;
	}

	/**
	 * Resolve staff title from cache.
	 *
	 * @param int $staff_id Staff post ID.
	 * @return string
	 */
	private function get_staff_title( int $staff_id ): string {
		if ( isset( $this->staff_title_cache[ $staff_id ] ) ) {
			return $this->staff_title_cache[ $staff_id ];
		}

		$post = get_post( $staff_id );
		if ( ! $post instanceof WP_Post ) {
			$this->staff_title_cache[ $staff_id ] = '';
			return '';
		}

		$this->staff_title_cache[ $staff_id ] = vkbm_get_resource_display_name( $staff_id );

		return $this->staff_title_cache[ $staff_id ];
	}

	/**
	 * Render custom fields for Quick Edit.
	 *
	 * @param string $column_name Column key.
	 * @param string $post_type   Post type.
	 */
	public function render_quick_edit_fields( string $column_name, string $post_type ): void {
		if ( self::POST_TYPE !== $post_type ) {
			return;
		}

		// Render once (WordPress calls this per visible custom column).
		static $rendered = false;
		if ( $rendered ) {
			return;
		}

		$columns = array( 'vkbm_price', 'vkbm_duration', 'vkbm_buffer_after', 'vkbm_other_conditions' );
		if ( Staff_Editor::is_enabled() ) {
			$columns[] = 'vkbm_staff';
		}
		if ( ! in_array( $column_name, $columns, true ) ) {
			return;
		}

		$rendered = true;

		$staff_posts = array();
		if ( Staff_Editor::is_enabled() ) {
			$staff_posts = get_posts(
				array(
					'post_type'      => Resource_Post_Type::POST_TYPE,
					'post_status'    => array( 'publish' ),
					'posts_per_page' => -1,
					'orderby'        => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
				)
			);
		}
		$tax_label = VKBM_Helper::get_tax_included_label();

		wp_nonce_field( 'vkbm_service_menu_quick_edit', '_vkbm_service_menu_quick_nonce' );
		?>
			<fieldset class="inline-edit-col-right vkbm-service-menu-quick-edit">
				<div class="inline-edit-col">
					<div class="inline-edit-group">
						<label>
							<?php
							/**
							 * #515 レビュー対応（植草）: ラベルが「Price」から「Basic price」に伸び、
							 * 税込ラベル付きだと「Basic price (tax included)」相当になる。他のラベルと
							 * 同じ固定10emの列幅・nowrapのままだと入力欄に重なるおそれがあるため、
							 * このラベルだけ vkbm-qe-base-price-title を付けて折り返しを許容する
							 * （design-rules「日本語で10文字を超える場合はnowrap必須ではない」と同じ考え方を
							 * 英語ラベルにも適用）。折り返しても列幅（10em）の内側で改行されるだけなので、
							 * 入力欄への重なりは起きない。
							 */
							?>
							<span class="title vkbm-qe-base-price-title">
								<?php
								esc_html_e( 'Basic price', 'vk-booking-manager' );
								if ( '' !== $tax_label ) {
									echo ' ' . esc_html( $tax_label );
								}
								?>
							</span>
							<span class="input-text-wrap">
								<?php
								/**
								 * #515: 区分で設定されているメニューでも、この基本料金欄は disabled/readonly に
								 * しない。空送信すると save_quick_edit() -> update_meta_value() が
								 * _vkbm_base_price メタごと削除してしまうため（disabled/readonly は値を送信
								 * しないか、readonly でも意図に反して編集を制限するため）。「基本料金は使われ
								 * ない」旨は下の注記（vkbm-qe-price-tiers-notice）で伝え、入力欄自体は常に
								 * 編集可能なままにする。
								 *
								 * aria-describedby はここでは固定で付けない。行ごとに区分の有無が変わるため、
								 * PHP側で常時付けると区分を使っていない行でも「非表示の注記」を指したままになる
								 * （hidden 要素への aria-describedby はスクリーンリーダーの実装によって扱いが
								 * 割れるため、確実に無くす）。JS（service-menu-quick-edit.js）が
								 * usesPriceTiers の値に応じて行ごとに付け外しする（安藤レビュー指摘）。
								 */
								?>
								<input type="number" name="vkbm_service_menu_quick[base_price]" class="vkbm-qe-base-price" min="0" step="1" value="" />
							</span>
						</label>
						<?php
						/**
						 * #515: 料金区分で設定されているメニューの行だけ、JS
						 * （service-menu-quick-edit.js）が hidden を外して表示する注記とリンク。
						 * label の外に置く理由・aria-describedby の使い方は、直後のバッファ説明文と同じ
						 * （label 内に置くとスクリーンリーダーが入力欄名にリンク文言まで連結して読み上げる）。
						 * リンク href は行ごとに異なる編集画面URLのため、初期値は "#" とし JS が
						 * data-price-tiers-edit-url から差し込む。
						 *
						 * 説明文とリンクは `<br>` で余白を作らず（design-rules の「`<br />` で余白を作らない」）、
						 * 2つの `<p>` に分けて CSS のマージン（vkbm-qe-buffer-after-description と同じ手法）で
						 * 分離する。aria-describedby の対象は外側の div の id 1つのまま。`hidden` 属性自体は
						 * 読み上げを止めない（aria-describedby で参照された文はスクリーンリーダーに読み上げ
						 * られる）ため、区分を使わない行では JS（service-menu-quick-edit.js）が基本料金欄の
						 * aria-describedby を外し、この注記が読み上げられないようにする（安藤レビュー指摘）。
						 */
						?>
						<div class="description vkbm-qe-price-tiers-notice" id="vkbm-qe-price-tiers-notice" hidden>
							<p class="vkbm-qe-price-tiers-notice-text">
							<?php
							echo esc_html(
								vkbm_get_admin_menu_label_text(
									__( 'This menu uses price categories, so the basic price is not used for bookings.', 'vk-booking-manager' ),
									/* translators: %1$s: 設定したメニューの呼び方。 */
									__( 'This %1$s uses price categories, so the basic price is not used for bookings.', 'vk-booking-manager' )
								)
							);
							?>
							</p>
							<p class="vkbm-qe-price-tiers-notice-link"><a href="#" class="vkbm-qe-price-tiers-link" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Edit price categories', 'vk-booking-manager' ); ?></a></p>
						</div>
						<?php
						// #391: クイック編集はテンプレートを一覧ページに1回だけ描画し、JS側で行ごとの
						// データ属性を差し込む方式のため、この時点では対象の特定メニューIDが無い
						// （どの行に適用されるか未確定）。メニュー単位の判定はできないため、
						// サイト全体の指名機能スイッチのみで表示可否を決める（従来どおり）。
						?>
						<?php // 宿泊のサイトは客室ごとの追加料金を使わないため、この欄を出さない。 ?>
						<?php if ( Staff_Editor::is_nomination_enabled() && ! Industry_Presets::supports( 'lodging' ) ) : ?>
						<label>
							<span class="title"><?php echo esc_html( vkbm_get_nomination_fee_label() ); ?></span>
							<span class="input-text-wrap">
								<label>
									<input type="checkbox" name="vkbm_service_menu_quick[disable_nomination_fee]" class="vkbm-qe-disable-nomination-fee" value="1" />
									<?php
									echo esc_html(
										vkbm_get_admin_menu_label_text(
											__( 'Disable for this service menu', 'vk-booking-manager' ),
											/* translators: %1$s: 設定したメニューの呼び方。 */
											__( 'Disable for this %1$s', 'vk-booking-manager' )
										)
									);
									?>
								</label>
								<?php
								// #412 B-5: クイック編集はメニュー単位で指名を無効化しているかどうかを
								// 判定できないため（上記コメント参照）、このチェックはメニュー単位で
								// 指名を使っていない場合は意味を持たないことを注記する。
								?>
								<p class="description">
								<?php
								echo esc_html(
									vkbm_get_admin_menu_label_text(
										__( 'Ignored if this service menu does not use staff nomination.', 'vk-booking-manager' ),
										/* translators: %1$s: 設定したメニューの呼び方。 */
										__( 'Ignored if this %1$s does not use staff nomination.', 'vk-booking-manager' )
									)
								);
								?>
								</p>
							</span>
						</label>
						<?php endif; ?>
						<label>
							<span class="title"><?php echo esc_html( vkbm_get_duration_label() ); ?></span>
							<span class="input-text-wrap">
								<input type="number" name="vkbm_service_menu_quick[duration_minutes]" class="vkbm-qe-duration-minutes" min="0" step="1" value="" /> <?php esc_html_e( 'minutes', 'vk-booking-manager' ); ?>
							</span>
						</label>
						<label>
							<span class="title"><?php esc_html_e( 'Reservation deadline', 'vk-booking-manager' ); ?></span>
							<span class="input-text-wrap">
								<input type="number" name="vkbm_service_menu_quick[reservation_deadline_hours]" class="vkbm-qe-reservation-deadline-hours" min="0" step="1" value="" /> <?php esc_html_e( 'hours ago', 'vk-booking-manager' ); ?>
							</span>
						</label>
						<label>
							<span class="title"><?php esc_html_e( 'Post-service buffer', 'vk-booking-manager' ); ?></span>
							<span class="input-text-wrap">
								<input type="number" name="vkbm_service_menu_quick[buffer_after_minutes]" class="vkbm-qe-buffer-after-minutes" min="0" step="1" value="" aria-describedby="vkbm-qe-buffer-after-minutes-description" /> <?php esc_html_e( 'minutes', 'vk-booking-manager' ); ?>
							</span>
						</label>
						<?php
						/**
						 * この説明文（リンク付き）は input と紐付く label の内側には置かない。
						 * label 内に置くと、スクリーンリーダーが入力欄の名前としてリンク文言まで
						 * 連結して読み上げてしまう。
						 * label の外に出しつつ、aria-describedby で入力欄と説明文の関連付けを保つ。
						 */
						?>
						<p class="description vkbm-qe-buffer-after-description" id="vkbm-qe-buffer-after-minutes-description">
							<?php
							// 未記入の場合の説明（基本設定画面の該当欄へのリンク付き）。
							printf(
								/* translators: %s: link to the post-service buffer setting on the provider settings page. */
								esc_html__( 'If it is left blank, the information entered on %s will be reflected.', 'vk-booking-manager' ),
								sprintf(
									'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
									esc_url( admin_url( 'admin.php?page=vkbm-provider-settings&tab=system#vkbm-service-menu-buffer-after-default' ) ),
									esc_html__( 'Post-service buffer on the General Settings page', 'vk-booking-manager' )
								)
							);
							?>
						</p>
						<?php if ( Staff_Editor::is_enabled() ) : ?>
							<?php
							// 担当できるリソース（#485）。「すべて」「選ぶ」のラジオ2択にし、「選ぶ」のときだけ
							// 個別チェックリストを表示する（表示切替は service-menu-quick-edit.js。編集画面と同じ作法）。
							// クイック編集は行 DOM を投稿間で使い回すため、id ではなく class と name で扱い、
							// 現在値のプリフィルは JS が data-staff-all / data-staff-ids から行う。
							$quick_edit_staff_label = self::get_available_staff_label();
							?>
							<?php
							// role="group" + aria-label で、ラジオ2つとチェックリストの集合が「担当できるリソース」の
							// グループであることを読み上げに伝える（メタボックス側の fieldset + legend と同等。植草レビュー）。
							// fieldset + legend にしないのは、.vkbm-qe-staff に display: grid を当てているため legend が
							// グリッド項目にならず 10em + 1fr の2列が崩れるため。
							?>
							<div class="vkbm-qe-staff" role="group" aria-label="<?php echo esc_attr( $quick_edit_staff_label ); ?>">
								<span class="title"><?php echo esc_html( $quick_edit_staff_label ); ?></span>
								<span class="input-text-wrap">
									<label class="vkbm-qe-staff-mode">
										<input type="radio" name="vkbm_service_menu_quick[staff_all]" class="vkbm-qe-staff-all" value="1" />
										<?php echo esc_html( self::get_all_staff_option_label() ); ?>
									</label>
									<label class="vkbm-qe-staff-mode">
										<input type="radio" name="vkbm_service_menu_quick[staff_all]" class="vkbm-qe-staff-all" value="0" checked />
										<?php echo esc_html( self::get_choose_staff_option_label() ); ?>
									</label>
									<ul class="vkbm-qe-staff-checkboxes">
										<?php foreach ( $staff_posts as $staff_post ) : ?>
											<?php if ( ! $staff_post instanceof WP_Post ) : ?>
												<?php continue; ?>
											<?php endif; ?>
											<li>
												<label>
													<input type="checkbox" name="vkbm_service_menu_quick[staff_ids][]" class="vkbm-qe-staff-id" value="<?php echo esc_attr( (string) $staff_post->ID ); ?>" />
													<?php echo esc_html( get_the_title( $staff_post ) ); ?>
												</label>
											</li>
										<?php endforeach; ?>
									</ul>
								</span>
							</div>
						<?php endif; ?>
						<label>
							<span class="title"><?php echo esc_html( vkbm_get_other_conditions_label() ); ?></span>
							<span class="input-text-wrap">
								<textarea name="vkbm_service_menu_quick[other_conditions]" class="vkbm-qe-other-conditions" rows="6"></textarea>
							</span>
						</label>
						<label>
							<span class="title"><?php esc_html_e( 'Reservation date', 'vk-booking-manager' ); ?></span>
							<span class="input-text-wrap">
								<select name="vkbm_service_menu_quick[reservation_day_type]" class="vkbm-qe-reservation-day-type">
									<option value=""><?php esc_html_e( 'Not specified', 'vk-booking-manager' ); ?></option>
									<option value="weekend"><?php esc_html_e( 'Saturdays and Sundays only', 'vk-booking-manager' ); ?></option>
									<option value="weekday"><?php esc_html_e( 'Weekdays only', 'vk-booking-manager' ); ?></option>
									<?php
									// 曜日指定・日付指定は詳細設定が必要でクイック編集では設定できない。
									// 既定は disabled にして新規選択を防ぎ（詳細未設定のまま選ぶと保存時に無通知で
									// 指定なしへ戻るのを防ぐ）、現在値が custom のメニューでのみ JS で有効化して
									// 既存値を表示・保持できるようにする。title で理由を説明する。
									$custom_option_title = esc_attr(
										vkbm_get_admin_menu_label_text(
											__( 'This option requires detailed settings. Edit it in the full service menu editor.', 'vk-booking-manager' ),
											/* translators: %1$s: 設定したメニューの呼び方。 */
											Nomination_Min_Guests_Message::join_sentences( __( 'This option requires detailed settings.', 'vk-booking-manager' ), __( 'Edit it in the full %1$s editor.', 'vk-booking-manager' ) )
										)
									);
									?>
									<option value="custom_weekday" disabled title="<?php echo esc_attr( $custom_option_title ); ?>"><?php esc_html_e( 'Specified days of the week', 'vk-booking-manager' ); ?></option>
									<option value="custom_date" disabled title="<?php echo esc_attr( $custom_option_title ); ?>"><?php esc_html_e( 'Specified dates', 'vk-booking-manager' ); ?></option>
								</select>
							</span>
						</label>
					</div>
				</div>
			</fieldset>
			<?php
	}

	/**
	 * Enqueue Quick Edit JS for service menu list table.
	 *
	 * @param string $hook_suffix Current admin hook.
	 */
	public function enqueue_quick_edit_assets( string $hook_suffix ): void {
		if ( 'edit.php' !== $hook_suffix ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style( Common_Styles::ADMIN_HANDLE );

		wp_enqueue_script(
			'vkbm-service-menu-quick-edit',
			VKBM_PLUGIN_DIR_URL . 'assets/js/service-menu-quick-edit.js',
			array( 'jquery', 'inline-edit-post' ),
			VKBM_VERSION,
			true
		);
	}

	/**
	 * Persist Quick Edit submissions (price/duration/buffer).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post instance.
	 * @param bool    $update  Whether this is an existing post being updated.
	 */
	public function save_quick_edit( int $post_id, WP_Post $post, bool $update ): void {
		if ( ! $update ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( self::POST_TYPE !== $post->post_type ) {
			return;
		}

		if ( ! isset( $_POST['_vkbm_service_menu_quick_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verification just below.
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['_vkbm_service_menu_quick_nonce'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		if ( ! wp_verify_nonce( $nonce, 'vkbm_service_menu_quick_edit' ) ) {
			return;
		}

		if ( ! current_user_can( Capabilities::MANAGE_SERVICE_MENUS, $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST['vkbm_service_menu_quick'] ) || ! is_array( $_POST['vkbm_service_menu_quick'] ) ) {
			return;
		}

		$base_price           = $this->sanitize_numeric_value( isset( $_POST['vkbm_service_menu_quick']['base_price'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['base_price'] ) ) : '' );
		$duration             = $this->sanitize_numeric_value( isset( $_POST['vkbm_service_menu_quick']['duration_minutes'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['duration_minutes'] ) ) : '' );
		$buffer_after         = $this->sanitize_numeric_value( isset( $_POST['vkbm_service_menu_quick']['buffer_after_minutes'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['buffer_after_minutes'] ) ) : '' );
		$reservation_deadline = $this->sanitize_numeric_value( isset( $_POST['vkbm_service_menu_quick']['reservation_deadline_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['reservation_deadline_hours'] ) ) : '' );
		$staff_input          = self::read_quick_edit_staff_input();
		$staff_ids            = $staff_input['staff_ids'];
		$staff_all            = $staff_input['staff_all'];
		// 「選ぶ」でチェックが0件の入力は、保存前の確認（validate_quick_edit_staff_selection()）で止めている。
		// 確認を通らずに届いた場合も、担当の設定だけは保存済みの値を残す（#1144）。
		if ( null !== $staff_ids && null !== $staff_all && ! self::is_valid_staff_selection( '1' === $staff_all, $staff_ids ) ) {
			$staff_ids = null;
			$staff_all = null;
		}
		$other_conditions       = isset( $_POST['vkbm_service_menu_quick']['other_conditions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['vkbm_service_menu_quick']['other_conditions'] ) ) : '';
		$reservation_day_type   = Reservation_Day::sanitize_type( isset( $_POST['vkbm_service_menu_quick']['reservation_day_type'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['reservation_day_type'] ) ) : '' );
		$disable_nomination_fee = ! empty( $_POST['vkbm_service_menu_quick']['disable_nomination_fee'] ) ? '1' : '';

		$this->update_meta_value( $post_id, '_vkbm_base_price', $base_price );
		$this->update_meta_value( $post_id, '_vkbm_duration_minutes', $duration );
		$this->update_meta_value( $post_id, '_vkbm_buffer_after_minutes', $buffer_after );
		$this->update_meta_value( $post_id, '_vkbm_reservation_deadline_hours', $reservation_deadline );
		if ( null !== $staff_ids ) {
			// 「すべて」選択中でも個別選択は消さずに保持する（「選ぶ」へ戻したとき復元するため）。
			$this->update_meta_value( $post_id, self::META_STAFF_IDS, $staff_ids, true );
		}
		if ( null !== $staff_all ) {
			// '' のときは update_meta_value() がメタを削除し、未設定（既定 false）に戻る。
			$this->update_meta_value( $post_id, self::META_STAFF_ALL, $staff_all );
		}
		$this->update_meta_value( $post_id, self::META_OTHER_CONDITIONS, $other_conditions );
		// 宿泊のサイトではこの欄を出さず送信されないため、保存済みの値を空で上書きしない。
		if ( ! Industry_Presets::supports( 'lodging' ) ) {
			$this->update_meta_value( $post_id, self::META_DISABLE_NOMINATION_FEE, $disable_nomination_fee );
		}
		// 種別を変えていない保存では、期限を過ぎた日付指定も保持する。
		$saved_meta = Service_Menu_Validator::snapshot( $post_id );
		if ( (string) ( $saved_meta[ self::META_RESERVATION_DAY_TYPE ] ?? '' ) !== $reservation_day_type ) {
			$result = Service_Menu_Validator::validate( $saved_meta, array( self::META_RESERVATION_DAY_TYPE => $reservation_day_type ), Service_Menu_Validator::context() );
			// クイック編集で入力できない定員・料金・提供期間へ整形を波及させない。
			$day_keys              = array( self::META_RESERVATION_DAY_TYPE, Reservation_Day::META_CUSTOM_WEEKDAYS, Reservation_Day::META_CUSTOM_DATES );
			$result['values']      = array_intersect_key( $result['values'], array_flip( $day_keys ) );
			$result['delete_meta'] = array_intersect( $result['delete_meta'], $day_keys );
			Service_Menu_Validator::persist( $post_id, $result );
		}
	}

	/**
	 * クイック編集で送信された「担当できるリソース」の入力を読み取る。
	 *
	 * Pro 版で送信されたときだけ値を返す。無料版や、ラジオを含まない古い行 DOM からの送信では
	 * どちらも null を返し、保存済みの値を触らない。
	 * 呼び出し元でノンス（_vkbm_service_menu_quick_nonce）を確認してから使うこと。
	 *
	 * @return array{staff_ids: array<int>|null, staff_all: string|null} staff_all は「すべて」なら '1'、「選ぶ」なら ''。
	 */
	private static function read_quick_edit_staff_input(): array {
		$input = array(
			'staff_ids' => null,
			'staff_all' => null,
		);

		if ( ! Staff_Editor::is_enabled() ) {
			return $input;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- 呼び出し元で確認済み。
		// 「すべてのリソースが担当できる」ラジオ（#485）を含まない送信では、チェックが無いことを
		// 「0件を選んだ」と区別できないため、担当 ID も読まずに保存済みの値を残す（#1144）。
		if ( ! isset( $_POST['vkbm_service_menu_quick']['staff_all'] ) ) {
			return $input;
		}
		$input['staff_all'] = '1' === sanitize_text_field( wp_unslash( $_POST['vkbm_service_menu_quick']['staff_all'] ) ) ? '1' : '';
		$input['staff_ids'] = self::normalize_staff_ids( isset( $_POST['vkbm_service_menu_quick']['staff_ids'] ) && is_array( $_POST['vkbm_service_menu_quick']['staff_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['vkbm_service_menu_quick']['staff_ids'] ) ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by array_map( 'absint' ) and normalize_staff_ids().
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $input;
	}

	/**
	 * クイック編集の保存前に、「担当できるリソースを選ぶ」でチェックが0件なら保存を止める（#1144）。
	 *
	 * wp_ajax_inline-save の保存処理（優先度1）より前（優先度0）で動く。止めるときは wp_die() で
	 * 案内文を返し、クイック編集の行内のエラー欄に表示させる（WordPress 本体の表示処理を使う）。
	 * サービスメニュー以外の送信、ノンスが無い・合わない送信、無料版では何もしない。
	 */
	public function validate_quick_edit_staff_selection(): void {
		if ( ! Staff_Editor::is_enabled() ) {
			return;
		}

		if ( ! isset( $_POST['post_type'], $_POST['_vkbm_service_menu_quick_nonce'] ) || self::POST_TYPE !== sanitize_key( wp_unslash( $_POST['post_type'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verification just below.
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_vkbm_service_menu_quick_nonce'] ) ), 'vkbm_service_menu_quick_edit' ) ) {
			return;
		}

		// 入力を読み取り、「選ぶ」でチェックが0件のときだけ止める。
		$staff_input = self::read_quick_edit_staff_input();
		if ( null === $staff_input['staff_all'] || null === $staff_input['staff_ids'] ) {
			return;
		}

		if ( self::is_valid_staff_selection( '1' === $staff_input['staff_all'], $staff_input['staff_ids'] ) ) {
			return;
		}

		wp_die( esc_html( self::get_staff_unselected_notice() ) );
	}

	/**
	 * 「担当できるリソース」の入力が保存できる組み合わせかを返す（#1144）。
	 *
	 * 「すべてのリソースが担当できる」を選んでいるか、個別に1件以上選んでいれば保存できる。
	 * 「選ぶ」でチェックが0件のときだけ保存できない（担当できるリソースがいないメニューを作らせないため）。
	 *
	 * @param bool       $staff_all 「すべてのリソースが担当できる」を選んでいれば true。
	 * @param array<int> $staff_ids 個別に選んだリソースID。
	 * @return bool 保存できる組み合わせなら true。
	 */
	public static function is_valid_staff_selection( bool $staff_all, array $staff_ids ): bool {
		return $staff_all || array() !== self::normalize_staff_ids( $staff_ids );
	}

	/**
	 * 「担当できるリソースが選ばれていません」の案内文を返す（#485）。
	 *
	 * 編集画面の案内欄（PHP の初期描画と service-menu-editor.js）と、保存を止めたときのエラー（#1144）で
	 * 同じ文言を使う。翻訳関数は1文ごとに分け、リソースラベル（複数形）を差し込んで連結する。
	 *
	 * @return string 案内文（2文）。
	 */
	public static function get_staff_unselected_notice(): string {
		$plural_label = vkbm_get_resource_label_plural();

		return sprintf(
			/* translators: %s: resource label (plural), e.g. "Staff". */
			__( 'No %s have been selected to be in charge.', 'vk-booking-manager' ),
			$plural_label
		) . ' ' . sprintf(
			/* translators: 1: resource label (plural), e.g. "Staff". 2: label of the "All ... can be in charge" option. */
			__( 'Check the %1$s, or select "%2$s".', 'vk-booking-manager' ),
			$plural_label,
			self::get_all_staff_option_label()
		);
	}

	/**
	 * 数値を0以上の整数文字列へ整え、空欄・非数値は空文字にする。
	 *
	 * @param mixed $raw 入力値。
	 * @return string 保存する数値文字列。
	 */
	public function sanitize_numeric_value( $raw ): string {
		$raw = trim( (string) $raw );

		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return '';
		}

		$value = max( 0, (int) $raw );

		return (string) $value;
	}

	/**
	 * Update or delete post meta.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $meta_key    Meta key.
	 * @param mixed  $value       Value to store.
	 * @param bool   $allow_array Whether to allow array values.
	 */
	private function update_meta_value( int $post_id, string $meta_key, $value, bool $allow_array = false ): void {
		if ( ! $allow_array && '' === $value ) {
			delete_post_meta( $post_id, $meta_key );
			return;
		}

		if ( $allow_array && empty( $value ) ) {
			delete_post_meta( $post_id, $meta_key );
			return;
		}

		update_post_meta( $post_id, $meta_key, $value );
	}

	/**
	 * Sanitize staff ID array for quick edit and the REST meta API.
	 *
	 * register_meta() の sanitize_callback としても登録しているため public にしている。
	 * private のままだと register_meta() 側の is_callable() 判定が false になり、
	 * フィルターが付かずに REST 書き込みが schema 検証だけで通ってしまう（#485 で修正）。
	 *
	 * @param mixed $ids Raw IDs.
	 * @return array<int>
	 */
	public function sanitize_staff_ids( $ids ): array {
		return self::normalize_staff_ids( $ids );
	}

	/**
	 * 担当リソースID配列を正規化する（int キャスト・0以下の除外・重複排除・添字の詰め直し）。
	 *
	 * 保存時の sanitize と読み取り時の正規化で同じ規則を使うために1か所へまとめている。
	 *
	 * @param mixed $ids 正規化前の値（配列以外は空配列として扱う）。
	 * @return array<int> 正規化済みのリソースID配列。
	 */
	private static function normalize_staff_ids( $ids ): array {
		if ( ! is_array( $ids ) ) {
			return array();
		}

		$ids = array_map(
			static function ( $id ) {
				return (int) $id;
			},
			$ids
		);

		$ids = array_filter(
			$ids,
			static function ( int $id ): bool {
				return $id > 0;
			}
		);

		return array_values( array_unique( $ids ) );
	}

	/**
	 * メニューで「すべてのリソースが担当できる」（META_STAFF_ALL）が選ばれているかを返す（#485）。
	 *
	 * 無料版（Staff_Editor::is_enabled() === false）ではメニュー側の担当設定自体を使わない
	 * （担当は常に基本スタッフ1名）ため、メタの値に関わらず常に false を返す。
	 * Pro 版から無料版へ切り替えてメタが残っていても、無料版の挙動に影響させない。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 「すべて」が選ばれていれば true。
	 */
	public static function is_all_staff_assigned( int $menu_id ): bool {
		if ( $menu_id <= 0 || ! Staff_Editor::is_enabled() ) {
			return false;
		}

		return (bool) get_post_meta( $menu_id, self::META_STAFF_ALL, true );
	}

	/**
	 * メニューに個別選択で保存されている担当リソースID配列（META_STAFF_IDS）を返す（#485）。
	 *
	 * 「すべて」フラグの状態は見ない。編集画面のチェックボックスの初期状態や
	 * クイック編集のプリフィルなど「保存されている個別選択そのもの」が必要な箇所で使う。
	 * 予約・表示で実際に担当できるリソースを求めるときは get_assignable_staff_ids() を使う。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return array<int> 正規化済みのリソースID配列（未設定は空配列）。
	 */
	public static function get_selected_staff_ids( int $menu_id ): array {
		if ( $menu_id <= 0 ) {
			return array();
		}

		return self::normalize_staff_ids( get_post_meta( $menu_id, self::META_STAFF_IDS, true ) );
	}

	/**
	 * メニューを実際に担当できるリソースID配列を返す（読み取り側の単一の入口、#485）。
	 *
	 * - 「すべて」（is_all_staff_assigned()）のとき: 公開中の全リソースID
	 *   （表示順は管理画面のリソース並び順 menu_order → タイトル）。
	 * - それ以外: 個別選択（META_STAFF_IDS）を正規化した配列。空配列（未設定）はそのまま
	 *   空配列を返し、「未設定」の意味は変えない（自動割当不可として扱うのは呼び出し側の従来どおり）。
	 *
	 * 空き枠計算・予約下書き・予約確定・お気に入り・メニュー一覧の絞り込み・カード表示は
	 * すべてこのメソッドを通し、「すべて」の展開ロジックを複製しない。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return array<int> 担当できるリソースID配列。
	 */
	public static function get_assignable_staff_ids( int $menu_id ): array {
		if ( $menu_id <= 0 ) {
			return array();
		}

		$is_all    = self::is_all_staff_assigned( $menu_id );
		$staff_ids = $is_all ? self::get_published_resource_ids() : self::get_selected_staff_ids( $menu_id );

		/**
		 * メニューを担当できるリソースID配列を絞り込む・差し替えるためのフィルター（#485）。
		 *
		 * 将来「指名不可」などリソース側の属性で候補から外す必要が出たときに、
		 * 読み取り側の各所を触らずここ1か所で除外できるようにする拡張点。
		 *
		 * @param array<int> $staff_ids 担当できるリソースID配列（正規化済み）。
		 * @param int        $menu_id   サービスメニューの投稿ID。
		 * @param bool       $is_all    「すべてのリソースが担当できる」が選ばれていれば true。
		 */
		$filtered = apply_filters( 'vkbm_menu_assignable_staff_ids', $staff_ids, $menu_id, $is_all );

		// フィルターの戻り値は「正の整数の一意な配列」という形式だけを再正規化する（配列以外は空配列、
		// 文字列IDは int 化、0以下と重複は除外）。実在する公開中のリソースかどうかは検証しない
		// （フィルター側がリソースを追加する用途を塞がないため）。存在しないIDが混ざった場合の扱いは
		// 呼び出し側で一様ではない。名前リスト表示（Menu_Loop_Block::render_meta_information()）や
		// お気に入りの判定（User_Favorites_Controller::is_resource_assignable()）では、公開中リソース
		// 一覧との突き合わせや公開状態の確認で無視されるが、担当できるリソース数を数える箇所
		// （Booking_Confirmation_Controller::count_menu_staff()、Booking_Draft_Controller の
		// $staff_count）は count() するだけで存在確認をしないため、フィルターが存在しないIDを
		// 足すと複数人一括予約の上限人数が水増しされ得る（安藤レビュー LOW）。
		return self::normalize_staff_ids( $filtered );
	}

	/**
	 * メニューを担当できる公開中のリソースが1件もいないかを返す（#1144）。
	 *
	 * 「選ぶ」でチェックが0件のメニューと、選んだリソースが全員削除・非公開になったメニューが該当する。
	 * 該当するメニューは指名の有無に関わらず予約を受け付けず、メニュー一覧・予約画面の選択肢から外し、
	 * 管理画面のお知らせで知らせる。
	 * 無料版（Staff_Editor::is_enabled() が false）は担当が常に基本スタッフ1名のため、常に false を返す。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 担当できる公開中のリソースがいなければ true。
	 */
	public static function has_no_assignable_staff( int $menu_id ): bool {
		if ( $menu_id <= 0 || ! Staff_Editor::is_enabled() ) {
			return false;
		}

		return array() === array_intersect( self::get_assignable_staff_ids( $menu_id ), self::get_published_resource_ids() );
	}

	/**
	 * WP_Query の引数から、担当できる公開中のリソースがいないメニューを外す（#1144）。
	 *
	 * post__not_in に足すだけでなく、post__in（REST の include など）が指定されているときは
	 * そこからも差し引く。WP_Query は post__in があると post__not_in を使わないため。
	 * post__in が該当メニューだけだった場合は、どのメニューも返らないよう array( 0 ) にする
	 * （空配列にすると絞り込み自体が無くなり、全件が返るため）。
	 * 無料版・該当メニューが無いときは引数をそのまま返す。
	 *
	 * @param array<string, mixed> $args WP_Query の引数。
	 * @return array<string, mixed> 除外を反映した引数。
	 */
	public static function exclude_unassigned_menus_from_query_args( array $args ): array {
		$unassigned_menu_ids = self::get_menu_ids_without_assignable_staff();
		if ( empty( $unassigned_menu_ids ) ) {
			return $args;
		}

		// 既存の除外指定を残したまま足す。
		$excluded_ids         = isset( $args['post__not_in'] ) && is_array( $args['post__not_in'] ) ? array_map( 'intval', $args['post__not_in'] ) : array();
		$args['post__not_in'] = array_values( array_unique( array_merge( $excluded_ids, $unassigned_menu_ids ) ) );

		// post__in の指定があれば、そこからも差し引く。
		if ( ! empty( $args['post__in'] ) && is_array( $args['post__in'] ) ) {
			$remaining_ids    = array_values( array_diff( array_map( 'intval', $args['post__in'] ), $unassigned_menu_ids ) );
			$args['post__in'] = array() !== $remaining_ids ? $remaining_ids : array( 0 );
		}

		return $args;
	}

	/**
	 * 担当できる公開中のリソースがいないサービスメニューの投稿IDを返す（#1144）。
	 *
	 * 判定は has_no_assignable_staff() と同じ。無料版では問い合わせをせずに空配列を返す。
	 *
	 * @param string|array<int,string> $post_status 対象にする投稿の状態（WP_Query の post_status）。既定はゴミ箱以外のすべて。
	 * @return array<int> 該当するメニューの投稿ID（メニューの並び順）。
	 */
	public static function get_menu_ids_without_assignable_staff( $post_status = 'any' ): array {
		if ( ! Staff_Editor::is_enabled() ) {
			return array();
		}

		// 「すべてのリソースが担当できる」のメニューは、公開中のリソースが1件でもいれば該当しない。
		// 判定は1件ずつ has_no_assignable_staff() に任せ、ここでは対象のメニューIDをまとめて取るだけにする。
		$menu_ids = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => $post_status,
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'orderby'                => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
			)
		);

		if ( empty( $menu_ids ) ) {
			return array();
		}

		$menu_ids = array_map( 'intval', $menu_ids );
		// 1件ずつメタを読むため、投稿本体とメタを先にまとめてキャッシュへ載せる。
		// メタだけでは足りない。値が保存されていないメタ（_vkbm_staff_all など）は登録した既定値を引くため、
		// WordPress が投稿タイプを調べに get_post() を呼び、メニュー1件ごとに投稿テーブルへ問い合わせてしまう。
		_prime_post_caches( $menu_ids, false, true );

		return array_values(
			array_filter(
				$menu_ids,
				static function ( int $menu_id ): bool {
					return self::has_no_assignable_staff( $menu_id );
				}
			)
		);
	}

	/**
	 * 公開中のリソース（vkbm_resource）の投稿IDを、管理画面の並び順で返す（#485）。
	 *
	 * リクエスト内キャッシュを使う。無効化条件は self::$published_resource_ids_cache を参照。
	 *
	 * @return array<int> 公開中リソースの投稿ID配列。
	 */
	public static function get_published_resource_ids(): array {
		if ( ! post_type_exists( Resource_Post_Type::POST_TYPE ) ) {
			return array();
		}

		// 投稿の追加・更新・削除があると wp_cache_get_last_changed( 'posts' ) の値が変わる。
		// 取得時点の値と一致する間だけキャッシュを使い、変わっていれば再取得する。
		$last_changed = (string) wp_cache_get_last_changed( 'posts' );
		if ( null !== self::$published_resource_ids_cache && self::$published_resource_ids_cache['last_changed'] === $last_changed ) {
			return self::$published_resource_ids_cache['ids'];
		}

		$ids = get_posts(
			array(
				'post_type'      => Resource_Post_Type::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
			)
		);

		$ids = self::normalize_staff_ids( $ids );

		self::$published_resource_ids_cache = array(
			'last_changed' => $last_changed,
			'ids'          => $ids,
		);

		return $ids;
	}

	/**
	 * 公開中リソースIDのリクエスト内キャッシュを破棄する（#485）。
	 *
	 * 通常は last_changed による自動無効化で足りるが、テストなどで明示的に破棄したい場合に使う。
	 */
	public static function clear_published_resource_ids_cache(): void {
		self::$published_resource_ids_cache = null;
	}

	/**
	 * 「すべての〇〇」（〇〇＝基本設定のリソースラベル複数形）の表示文言を返す（#485）。
	 *
	 * フロントのカード・管理画面一覧・編集画面のラジオボタンで同じ文言を使うため1か所にまとめる。
	 * リソースラベルは「スタッフ」以外（ルーム・コートなど人以外）にも変更されうるため
	 * 「全員」ではなくラベルを差し込む形にしている。
	 *
	 * @return string 例: 「すべてのスタッフ」。
	 */
	public static function get_all_staff_label(): string {
		return sprintf(
			/* translators: %s: resource label (plural), e.g. "Staff". */
			__( 'All %s', 'vk-booking-manager' ),
			vkbm_get_resource_label_plural()
		);
	}

	/**
	 * 「担当できる〇〇」（〇〇＝基本設定のリソースラベル複数形）の見出し文言を返す（#485）。
	 *
	 * 管理画面一覧の列見出し・クイック編集・編集画面の legend で共通に使う。
	 *
	 * @return string 例: 「担当できるスタッフ」。
	 */
	public static function get_available_staff_label(): string {
		return sprintf(
			/* translators: %s: resource label (plural), e.g. "Staff". */
			__( 'Available %s', 'vk-booking-manager' ),
			vkbm_get_resource_label_plural()
		);
	}

	/**
	 * ラジオ「すべての〇〇が担当できる」の選択肢文言を返す（#485）。
	 *
	 * 編集画面のメタボックスとクイック編集で同じ文言を使う。
	 *
	 * @return string 例: 「すべてのスタッフが担当できる」。
	 */
	public static function get_all_staff_option_label(): string {
		return sprintf(
			/* translators: %s: resource label (plural), e.g. "Staff". */
			__( 'All %s can be in charge', 'vk-booking-manager' ),
			vkbm_get_resource_label_plural()
		);
	}

	/**
	 * ラジオ「担当できる〇〇を選ぶ」の選択肢文言を返す（#485）。
	 *
	 * 編集画面のメタボックスとクイック編集で同じ文言を使う。
	 *
	 * @return string 例: 「担当できるスタッフを選ぶ」。
	 */
	public static function get_choose_staff_option_label(): string {
		return sprintf(
			/* translators: %s: resource label (plural), e.g. "Staff". */
			__( 'Choose which %s can be in charge', 'vk-booking-manager' ),
			vkbm_get_resource_label_plural()
		);
	}

	/**
	 * クイック編集のプリフィル用 data 属性を持つ非表示 span を出力する。
	 *
	 * 一覧の複数列（料金・所要時間・予約締切・サービス後バッファ）で同じ span を出すため、
	 * 属性名と値の組み立てをここに集約する（列ごとに printf を複製しない）。
	 *
	 * @param array<string, string> $data data 属性名（"data-" を除いたケバブケース）=> 値。
	 */
	private function render_quick_edit_data_span( array $data ): void {
		$attributes = '';
		foreach ( $data as $name => $value ) {
			// 属性名は本メソッドの呼び出し元が固定文字列で指定するため、値のみエスケープする。
			$attributes .= sprintf( ' data-%1$s="%2$s"', $name, esc_attr( (string) $value ) );
		}

		// $attributes は上で esc_attr 済み、クラス名・style は固定文字列。
		echo '<span class="vkbm-service-menu-qe" style="display:none"' . $attributes . '></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute values are escaped above.
	}

	/**
	 * Register the taxonomy used to group service menus.
	 */
	public function register_taxonomy(): void {
		if ( ! taxonomy_exists( self::TAXONOMY ) ) {
			$this->register_tag_taxonomy();
		}

		if ( ! taxonomy_exists( self::TAXONOMY_GROUP ) ) {
			$this->register_group_taxonomy();
		}
	}

	/**
	 * Register the taxonomy used to tag service menus.
	 */
	private function register_tag_taxonomy(): void {
		// ラベルの組み立て中は取得済みの呼び方を使う。
		$menu_label = \vkbm_get_custom_base_menu_label();
		$labels     = array(
			'name'              => \vkbm_get_admin_menu_label_text(
				__( 'Service Tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'singular_name'     => \vkbm_get_admin_menu_label_text(
				__( 'Service Tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'search_items'      => \vkbm_get_admin_menu_label_text(
				__( 'Find your service tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Search %s tags', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'all_items'         => \vkbm_get_admin_menu_label_text(
				__( 'All service tags', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'All %s tags', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'parent_item'       => \vkbm_get_admin_menu_label_text(
				__( 'Parent service tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Parent %s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'parent_item_colon' => \vkbm_get_admin_menu_label_text(
				__( 'Parent service tag:', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Parent %s tag:', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'edit_item'         => \vkbm_get_admin_menu_label_text(
				__( 'Edit service tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Edit %s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'update_item'       => \vkbm_get_admin_menu_label_text(
				__( 'Update service tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Update %s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'add_new_item'      => \vkbm_get_admin_menu_label_text(
				__( 'Add service tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Add %s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'new_item_name'     => \vkbm_get_admin_menu_label_text(
				__( 'New Service Tag Name', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'New %s tag name', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'menu_name'         => \vkbm_get_admin_menu_label_text(
				__( 'Service Tag', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s tag', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
		);

		$args = array(
			'labels'            => $labels,
			'public'            => false,
			'show_ui'           => true,
			'show_in_nav_menus' => false,
			'show_admin_column' => true,
			'show_in_rest'      => true,
			'hierarchical'      => true,
			'capabilities'      => array(
				'manage_terms' => Capabilities::MANAGE_SERVICE_MENUS,
				'edit_terms'   => Capabilities::MANAGE_SERVICE_MENUS,
				'delete_terms' => Capabilities::MANAGE_SERVICE_MENUS,
				'assign_terms' => Capabilities::MANAGE_SERVICE_MENUS,
			),
		);

		register_taxonomy( self::TAXONOMY, self::POST_TYPE, $args );
	}

	/**
	 * Register the taxonomy used to group service menus.
	 */
	private function register_group_taxonomy(): void {
		// ラベルの組み立て中は取得済みの呼び方を使う。
		$menu_label = \vkbm_get_custom_base_menu_label();
		$labels     = array(
			'name'              => \vkbm_get_admin_menu_label_text(
				__( 'Service Menu Group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'singular_name'     => \vkbm_get_admin_menu_label_text(
				__( 'Service Menu Group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'search_items'      => \vkbm_get_admin_menu_label_text(
				__( 'Search service menu group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Search %s groups', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'all_items'         => \vkbm_get_admin_menu_label_text(
				__( 'All service menu groups', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'All %s groups', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'parent_item'       => \vkbm_get_admin_menu_label_text(
				__( 'Parent service menu group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Parent %s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'parent_item_colon' => \vkbm_get_admin_menu_label_text(
				__( 'Parent service menu group:', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Parent %s group:', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'edit_item'         => \vkbm_get_admin_menu_label_text(
				__( 'Edit service menu group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Edit %s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'update_item'       => \vkbm_get_admin_menu_label_text(
				__( 'Update service menu group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Update %s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'add_new_item'      => \vkbm_get_admin_menu_label_text(
				__( 'Add service menu group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'Add %s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'new_item_name'     => \vkbm_get_admin_menu_label_text(
				__( 'New Service Menu Group Name', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( 'New %s group name', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
			'menu_name'         => \vkbm_get_admin_menu_label_text(
				__( 'Service Group', 'vk-booking-manager' ),
				/* translators: %s: メニューの呼び方。 */
				__( '%s group', 'vk-booking-manager' ),
				array(),
				false,
				$menu_label
			),
		);

		$args = array(
			'labels'            => $labels,
			'public'            => false,
			'show_ui'           => true,
			'show_in_nav_menus' => false,
			'show_admin_column' => true,
			'show_in_rest'      => true,
			'hierarchical'      => true,
			'capabilities'      => array(
				'manage_terms' => Capabilities::MANAGE_SERVICE_MENUS,
				'edit_terms'   => Capabilities::MANAGE_SERVICE_MENUS,
				'delete_terms' => Capabilities::MANAGE_SERVICE_MENUS,
				'assign_terms' => Capabilities::MANAGE_SERVICE_MENUS,
			),
		);

		register_taxonomy( self::TAXONOMY_GROUP, self::POST_TYPE, $args );
	}

	/**
	 * Render group display mode field on add form.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function render_group_term_add_fields( string $taxonomy ): void {
		if ( self::TAXONOMY_GROUP !== $taxonomy ) {
			return;
		}
		?>
		<div class="form-field term-display-mode-wrap">
			<label for="vkbm-menu-group-display-mode"><?php esc_html_e( 'Display mode when displaying all items', 'vk-booking-manager' ); ?></label>
			<select id="vkbm-menu-group-display-mode" name="vkbm_menu_group_display_mode">
				<option value="inherit"><?php esc_html_e( 'Use common settings', 'vk-booking-manager' ); ?></option>
				<option value="text"><?php esc_html_e( 'text', 'vk-booking-manager' ); ?></option>
				<option value="card"><?php esc_html_e( 'card', 'vk-booking-manager' ); ?></option>
			</select>
			<p class="description"><?php esc_html_e( 'Applies only when the menu loop displays all groups.', 'vk-booking-manager' ); ?></p>
		</div>
		<?php
		wp_nonce_field( 'vkbm_menu_group_display_mode', 'vkbm_menu_group_display_mode_nonce' );
	}

	/**
	 * Render group display mode field on edit form.
	 *
	 * @param \WP_Term $term     Term object.
	 * @param string   $taxonomy Taxonomy slug.
	 */
	public function render_group_term_edit_fields( \WP_Term $term, string $taxonomy ): void {
		if ( self::TAXONOMY_GROUP !== $taxonomy ) {
			return;
		}

		$value = (string) get_term_meta( (int) $term->term_id, self::TERM_GROUP_DISPLAY_MODE_META_KEY, true );
		$value = '' === $value ? 'inherit' : $value;
		?>
		<tr class="form-field term-display-mode-wrap">
			<th scope="row"><label for="vkbm-menu-group-display-mode"><?php esc_html_e( 'Display mode when displaying all items', 'vk-booking-manager' ); ?></label></th>
			<td>
				<select id="vkbm-menu-group-display-mode" name="vkbm_menu_group_display_mode">
					<option value="inherit" <?php selected( $value, 'inherit' ); ?>><?php esc_html_e( 'Use common settings', 'vk-booking-manager' ); ?></option>
					<option value="text" <?php selected( $value, 'text' ); ?>><?php esc_html_e( 'text', 'vk-booking-manager' ); ?></option>
					<option value="card" <?php selected( $value, 'card' ); ?>><?php esc_html_e( 'card', 'vk-booking-manager' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Applies only when the menu loop displays all groups.', 'vk-booking-manager' ); ?></p>
				<?php wp_nonce_field( 'vkbm_menu_group_display_mode', 'vkbm_menu_group_display_mode_nonce' ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save display mode for menu group terms.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_group_term_display_mode( int $term_id ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SERVICE_MENUS ) ) {
			return;
		}

		$nonce = isset( $_POST['vkbm_menu_group_display_mode_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_menu_group_display_mode_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified below.
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'vkbm_menu_group_display_mode' ) ) {
			return;
		}

		$raw_value = isset( $_POST['vkbm_menu_group_display_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['vkbm_menu_group_display_mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$value     = sanitize_key( is_string( $raw_value ) ? $raw_value : '' );
		$allowed   = array( 'inherit', 'text', 'card' );

		if ( ! in_array( $value, $allowed, true ) ) {
			$value = 'inherit';
		}

		if ( 'inherit' === $value ) {
			delete_term_meta( $term_id, self::TERM_GROUP_DISPLAY_MODE_META_KEY );
		} else {
			update_term_meta( $term_id, self::TERM_GROUP_DISPLAY_MODE_META_KEY, $value );
		}

		wp_cache_delete( $term_id, 'term_meta' );
	}

	/**
	 * REST での保存前のメタを、投稿 ID ごとに覚えておく。
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $menu_meta_before_rest_save = array();

	/**
	 * リビジョン復元前の提供期間（投稿 ID => 開始日・終了日・モード）。復元後の検証に使う。
	 *
	 * @var array<int, array{start: string, end: string, mode: string}>
	 */
	private array $service_period_before_revision_restore = array();

	/**
	 * REST での保存より前に、共通検証で使う保存済みメタを覚える（`rest_pre_insert_vkbm_service_menu` フィルター）。
	 *
	 * @param \stdClass|\WP_Error $prepared_post 保存される投稿データ。
	 * @param \WP_REST_Request    $request       リクエスト。
	 * @return \stdClass|\WP_Error 渡された投稿データ（変更しない）。
	 */
	public function remember_menu_meta_before_rest_save( $prepared_post, $request ) {
		if ( $prepared_post instanceof \stdClass && ! empty( $prepared_post->ID ) ) {
			$this->menu_meta_before_rest_save[ (int) $prepared_post->ID ] = Service_Menu_Validator::snapshot( (int) $prepared_post->ID );
		}

		return $prepared_post;
	}

	/**
	 * REST 保存後にメタの全体の状態を共通検証で正規化する（`rest_after_insert_vkbm_service_menu` アクション）。
	 *
	 * 泊のモードを期間へ固定し、単日では両端を一致させる。不正な日付や逆転した入力は前回値へ戻す。
	 * 新規作成で前回値が無い場合は無期限へ戻す。
	 *
	 * @param \WP_Post         $post    保存された投稿。
	 * @param \WP_REST_Request $request リクエスト。
	 */
	public function normalize_menu_meta_after_rest_save( $post, $request ): void {
		$previous = $this->menu_meta_before_rest_save[ (int) $post->ID ] ?? array();
		unset( $this->menu_meta_before_rest_save[ (int) $post->ID ] );
		$requested_meta = $request->get_param( 'meta' );
		$submitted      = is_array( $requested_meta ) ? $requested_meta : array();
		$input          = array();
		$current        = Service_Menu_Validator::snapshot( (int) $post->ID );
		// コアが公開・認可・整形したメタだけを共通検証へ渡す。
		foreach ( get_registered_meta_keys( 'post', self::POST_TYPE ) as $key => $settings ) {
			if ( ! empty( $settings['show_in_rest'] ) && array_key_exists( $key, $submitted ) ) {
				$input[ $key ] = $current[ $key ] ?? '';
			}
		}
		$result = Service_Menu_Validator::validate( $previous, $input, Service_Menu_Validator::context() );
		Service_Menu_Validator::persist( (int) $post->ID, $result );
	}

	/**
	 * リビジョン復元の前に、現在の提供期間を覚えておく（`wp_restore_post_revision` アクション。メタの復元より先に動かす）。
	 *
	 * 公開済みメニューの自動保存は REST の保存後の検証を通らずにリビジョンへ期間を保存するため、
	 * 逆転した期間を含むリビジョンが存在しうる。復元後に戻せるよう、復元前の値をここで保持する。
	 *
	 * @param int $post_id     復元先の投稿 ID。
	 * @param int $revision_id 復元するリビジョンの ID。
	 */
	public function remember_service_period_before_revision_restore( $post_id, $revision_id ): void {
		if ( self::POST_TYPE !== get_post_type( (int) $post_id ) ) {
			return;
		}

		$this->service_period_before_revision_restore[ (int) $post_id ] = Service_Period::get_period( (int) $post_id ) + array( 'mode' => Service_Period::get_mode( (int) $post_id ) );
	}

	/**
	 * リビジョン復元後に提供期間のモードと日付を検証する（`wp_restore_post_revision` アクション）。
	 *
	 * 泊のモードを期間へ固定し、不正な単日や逆転した期間は復元前の値へ戻す。
	 *
	 * @param int $post_id     復元先の投稿 ID。
	 * @param int $revision_id 復元したリビジョンの ID。
	 */
	public function normalize_service_period_after_revision_restore( $post_id, $revision_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $this->service_period_before_revision_restore[ $post_id ] ) ) {
			return;
		}

		$previous = $this->service_period_before_revision_restore[ $post_id ];
		unset( $this->service_period_before_revision_restore[ $post_id ] );

		$restored = Service_Period::get_period( $post_id );
		if ( self::is_night_unit( $post_id ) && 'single' === get_post_meta( $post_id, Service_Period::META_MODE, true ) ) {
			update_post_meta( $post_id, Service_Period::META_MODE, 'range' );
		}
		if ( ! ( 'single' === Service_Period::get_mode( $post_id ) && ( '' === $restored['start'] || $restored['start'] !== $restored['end'] ) ) && ! Service_Period::is_reversed( $restored['start'], $restored['end'] ) ) {
			return;
		}

		foreach ( array(
			Service_Period::META_START => $previous['start'],
			Service_Period::META_END   => $previous['end'],
			Service_Period::META_MODE  => $previous['mode'] ?? 'range',
		) as $meta_key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				update_post_meta( $post_id, $meta_key, $value );
			}
		}
	}

	/**
	 * Register REST-exposed post meta.
	 */
	public function register_meta(): void {
		// 編集画面と同じ数値の正規化を REST 保存にも適用する。
		foreach ( array( '_vkbm_duration_minutes', '_vkbm_buffer_after_minutes' ) as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => array( $this, 'sanitize_numeric_value' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}
		// 提供期間（開始日・終了日）。予約画面が REST のメニュー一覧から読み、終了済みの除外と初期表示月に使う。
		foreach ( array( Service_Period::META_START, Service_Period::META_END ) as $service_period_meta_key ) {
			register_post_meta(
				self::POST_TYPE,
				$service_period_meta_key,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => true,
					'sanitize_callback' => array( Service_Period::class, 'sanitize_date' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_post', $post_id );
					},
				)
			);
		}

		register_post_meta(
			self::POST_TYPE,
			Service_Period::META_MODE,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'range',
				'show_in_rest'      => array(
					'schema' => array(
						'type' => 'string',
						'enum' => array( 'range', 'single' ),
					),
				),
				'sanitize_callback' => array( Service_Period::class, 'sanitize_mode' ),
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		register_post_meta(
			self::POST_TYPE,
			'_vkbm_base_price',
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => array( $this, 'sanitize_price_meta' ),
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_HIDE_PRICE,
			array(
				'type'          => 'boolean',
				'single'        => true,
				'default'       => false,
				'show_in_rest'  => true,
				'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		// 時間枠のメニューの料金の単位（#1002）。「1ツアーあたり」のときだけ per_booking を保存する。
		// 業種プリセットが「アクティビティ・ツアー」のサイト（Pro 版）以外では REST からも書き込めない。
		register_post_meta(
			self::POST_TYPE,
			self::META_PRICE_UNIT,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): string {
					return Booking_Price::is_per_booking( $value ) ? Booking_Price::UNIT_PER_BOOKING : '';
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id ) && Industry_Presets::supports( 'per_booking_price' );
				},
			)
		);

		// 「1ツアーあたり」の規定人数を超えた分の追加料金（#1003）。使うときだけ '1' を保存する。
		// 料金の単位と同じく、業種プリセットが「アクティビティ・ツアー」のサイト以外では REST からも書き込めない。
		register_post_meta(
			self::POST_TYPE,
			self::META_EXTRA_GUEST_ENABLED,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): string {
					return '1' === (string) $value ? '1' : '';
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id ) && Industry_Presets::supports( 'per_booking_price' );
				},
			)
		);
		// 基本料金に含まれる人数（#1003）。1 以上の整数。
		register_post_meta(
			self::POST_TYPE,
			self::META_INCLUDED_GUESTS,
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					return max( 1, is_numeric( $value ) ? (int) $value : 1 );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id ) && Industry_Presets::supports( 'per_booking_price' );
				},
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_DISABLE_NOMINATION_FEE,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		// メニュー単位で指名機能を無効化するかどうか（#391）。既定OFF（＝指名を使う）。
		// サイト全体の指名機能スイッチがONのときだけ管理画面に入力欄が現れる（サイト全体OFF時は
		// メニュー単位の判定 is_nomination_enabled_for_menu() が常に false を返すため無意味になる）。
		register_post_meta(
			self::POST_TYPE,
			self::META_DISABLE_NOMINATION,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// 編集権限に加え、Pro版 かつ サイト全体の指名機能がON のときのみREST書き込みを許可する。
					// このメタ自体が「このメニューで指名機能を使うか」を決めるため、判定にメニュー単位の
					// is_nomination_enabled_for_menu()（このメタを読む関数）を使うと自己参照になる。
					// そのためサイト全体の設定（is_nomination_enabled()）だけをゲートに使う
					// （別データソースのサイト全体オプションを見るため、本メタ自身の自己参照は起きない）。
					//
					// 注意（#412 A-3）: 本メタ自身のゲートは上記の理由で安全だが、他のメニューメタ
					// （_vkbm_allow_multiple_guests・_vkbm_price_tiers・_vkbm_exclusive_* 等）の
					// auth_callback は本メタの保存済み値を is_nomination_enabled_for_menu() 経由で
					// 読むように変更済みである。そのため同一 REST リクエストで本メタと他のメニューメタを
					// 同時に送ると、WordPress がメタを処理する順序次第で他メタ側が stale な本メタの値を
					// 読んでしまい得る（＝順序依存）。権限昇格ではない（edit_post は既存の
					// _vkbm_disable_nomination_fee と同じ権限マッピングで、本メタのゲートは
					// それより厳しい「Pro版 かつ サイト全体の指名機能ON」を要求する）ため、
					// 許容する設計判断とする。順序に依存させたくないクライアントは、本メタを
					// 別リクエストで先に確定させてから他のメニューメタを送ること。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					$is_pro = class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE );
					return $is_pro && Staff_Editor::is_nomination_enabled();
				},
			)
		);

		// 最大同時予約人数（デフォルト1。Pro版で2以上に設定可能）。
		// Maximum simultaneous bookings per slot (default 1, configurable in Pro edition).
		register_post_meta(
			self::POST_TYPE,
			self::META_MAX_CAPACITY,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 1,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					$int = (int) $value;
					return max( 1, $int );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		// 最小催行人数（グループ開催型）。同じ時間枠の合計予約人数がこの値に達したら開催確定とみなす表示用設定。
		// デフォルト0は「制約なし（催行判定なし）」で従来挙動と完全互換。上限（max_capacity）との整合は
		// 共通検証（Service_Menu_Validator）でクランプする（register_meta では単体メタしか参照できないため）。
		register_post_meta(
			self::POST_TYPE,
			self::META_MIN_CAPACITY,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					// 0以上の整数に丸める（0=制約なし）。負値は0へ。
					return max( 0, (int) $value );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// 編集権限に加え、save_post() と同じ業務ゲート（Pro版 かつ 予約枠の定員機能ON）を
					// REST メタAPI経由の書き込みにも適用する。ゲート外で値を保持させると、後から
					// Pro版化・予約枠の定員機能を有効化した際に意図せず催行判定・受付制限が
					// 効き始めてしまうため、保存経路で防ぐ。
					//
					// #393（安藤レビュー指摘）: 以前はここに「指名OFF」条件も含めていたが、
					// Service_Menu_Editor::save_post() は #392 で「指名OFF」条件を外しており
					// （min_capacity は指名ONのメニューでも保存される）、この auth_callback だけが
					// 古いゲートのまま取り残されていた（指名を使うメニューでは REST 経由の
					// min_capacity 書き込みだけが拒否される不整合。管理画面の保存はクラシックな
					// $_POST 経由で auth_callback を通らないため実害はなかったが、save_post() 側の
					// ゲートと完全に一致させる）。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					$is_pro = class_exists( 'Free_Version_Deactivator' ) && \Free_Version_Deactivator::is_pro_edition( VKBM_PLUGIN_FILE );
					return $is_pro && Staff_Editor::is_slot_capacity_enabled();
				},
			)
		);

		// 複数人予約を許可するかどうか（Pro版・予約枠の定員機能ON時のみ有効。既定OFF）。
		// #392: 指名を使うメニューでも「1件の予約で申し込める人数」を定員まで受け付けられるようにするため、
		// 「指名OFF」条件は表示／保存条件から外した（このメニューで指名を使うか否かに関わらず設定できる）。
		register_post_meta(
			self::POST_TYPE,
			self::META_ALLOW_MULTIPLE_GUESTS,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// 編集権限に加え、save_post() と同じゲート（Pro版 かつ 予約枠の定員機能ON）をREST書き込みにも適用する。
					// これにより REST メタAPI経由で業務ロジック制約を迂回されるのを防ぐ（読み取りは show_in_rest で別途許可）。
					// #392: 以前は「指名OFF」も条件に含めていたが、指名を使うメニューでも複数人一括予約を
					// 利用できるようにするため外した（Staff_Editor::is_multi_guest_available_for_menu() 参照）。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_multi_guest_available_for_menu( $post_id );
				},
			)
		);

		// 貸し切り予約（予約が入ったらその時間帯を貸し切りにする）。複数人予約ON時のみ意味を持つ（既定OFF）。
		// ONのメニューでは予約確定時に予約レコードへ _vkbm_booking_exclusive が付与され、
		// 1件でも予約が入ると残り枠があっても他のユーザーは予約できなくなる（#304）。
		register_post_meta(
			self::POST_TYPE,
			self::META_EXCLUSIVE_WHEN_BOOKED,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// #392: 以前は複数人予約フラグ・料金区分と同じゲート（Pro版 かつ 指名OFF）を共有していたが、
					// 複数人予約フラグ・料金区分は指名OFF条件を外したため（is_multi_guest_available_for_menu()
					// 参照）、貸切系の3設定（本メタもその1つ）は専用の
					// Staff_Editor::is_exclusive_booking_available_for_menu()（Pro版 かつ 予約枠の定員機能ON）を
					// 使う。#440でこちらのゲートからも「指名OFF」条件を外し、指名を使う
					// メニューでもこの3設定を保存できるようにした（予約時の排他は「メニュー全体」ではなく
					// 「担当スタッフ単位」になる。実装は Booking_Draft_Controller /
					// Booking_Confirmation_Controller 側）。REST メタAPI経由で業務ロジック制約を
					// 迂回されるのを防ぐ（読み取りは show_in_rest で別途許可）。
					//
					// NOTE: ここでは _vkbm_allow_multiple_guests（保存済み値）は読まない。price_tiers と同様、
					// REST で「複数人予約ON＋貸し切りON」を同一リクエストで保存する際にメタの処理順序によって
					// stale な保存済み値で誤って拒否され得る（race）ため。複数人予約OFFのメニューに貸し切りメタが
					// 混入しても、受付停止の判定側 is_menu_exclusive_when_booked() がフルゲート（Pro＋全体の
					// 複数人予約ON＋メニューの allow ON）を再適用して無害化する（load-bearing な主防御）。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_exclusive_booking_available_for_menu( $post_id );
				},
			)
		);

		// ユーザーによる貸し切り指定を受け付けるか（#305）。複数人予約ON時のみ意味を持つ（既定OFF）。
		// ONのメニューでは、予約者がフロントの予約画面で「この時間帯を貸切にする」を選択でき、
		// 選択された予約には _vkbm_booking_exclusive が付与され、以降その枠は他のユーザーが予約できなくなる。
		register_post_meta(
			self::POST_TYPE,
			self::META_EXCLUSIVE_USER_SELECTABLE,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// #392: 貸切系の3設定（本メタもその1つ）専用のゲート
					// Staff_Editor::is_exclusive_booking_available_for_menu()（Pro版 かつ 予約枠の定員機能ON）を
					// REST 書き込みに適用する。#440でこのゲートから「指名OFF」条件を外し、
					// 指名を使うメニューでも保存できるようにした。メタAPI経由で業務ロジック制約を
					// 迂回されるのを防ぐ（読み取りは show_in_rest で別途許可）。
					// NOTE: ここでは保存済みの複数人予約フラグ（_vkbm_allow_multiple_guests）は読まない。
					// 料金区分・貸し切り設定と同様、同一リクエストで複数メタを保存する際の stale 値による
					// 誤拒否（race）を避けるため。複数人予約OFFのメニューにこのメタが混入しても、
					// フロント表示・サーバ側ガード（is_user_exclusive_selectable 相当のフルゲート再適用）で無害化する。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_exclusive_booking_available_for_menu( $post_id );
				},
			)
		);

		// 貸し切り料金（1人あたり・#305）。ユーザー貸し切り指定ONのメニューでのみ意味を持つ（既定0）。
		// 実際の課金額は「per_person × 申込人数」で、サーバ側（予約確定・下書き）で権威的に再計算する。
		register_post_meta(
			self::POST_TYPE,
			self::META_EXCLUSIVE_FEE_PER_PERSON,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					// 0以上の整数に丸める（負値は0）。
					return max( 0, (int) $value );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// #392: 貸切系の3設定専用のゲート（Staff_Editor::is_exclusive_booking_available_for_menu()）を適用する。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_exclusive_booking_available_for_menu( $post_id );
				},
			)
		);

		// 貸し切り料金を適用しない申込人数（#305）。この人数「以上」の申し込みでは貸し切り料金を加算しない。
		// 0（または空＝デフォルト0）は「上限なし＝常に加算」を意味する。ユーザー貸し切り指定ON時のみ意味を持つ。
		register_post_meta(
			self::POST_TYPE,
			self::META_EXCLUSIVE_FEE_EXEMPT_GUESTS,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					// 0以上の整数に丸める（0=上限なし＝常に加算）。負値は0へ。
					return max( 0, (int) $value );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// #392: 貸切系の3設定専用のゲート（Staff_Editor::is_exclusive_booking_available_for_menu()）を適用する。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_exclusive_booking_available_for_menu( $post_id );
				},
			)
		);

		// サブ画像（#623）。添付IDを並び順どおりに持つ整数配列。
		register_post_meta(
			self::POST_TYPE,
			self::META_GALLERY_IDS,
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
				'sanitize_callback' => array( self::class, 'sanitize_gallery_ids' ),
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		// 料金区分（大人料金・子供料金など）。複数人予約ON時のみ意味を持つ。
		// 1件でも定義すると基本料金×人数ではなく区分料金で計算する（併用なし）。
		// #392: 指名を使うメニューでも料金区分を利用できるようにするため、「指名OFF」条件は
		// 表示／保存条件から外した。
		register_post_meta(
			self::POST_TYPE,
			self::META_PRICE_TIERS,
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'array',
						'items'   => array(
							'type'       => 'object',
							'properties' => array(
								'label' => array( 'type' => 'string' ),
								'price' => array( 'type' => 'integer' ),
							),
						),
						'context' => array( 'view', 'edit' ),
					),
				),
				'sanitize_callback' => static function ( $value ): array {
					return Price_Tiers::sanitize_tiers( $value );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// 編集権限に加え、複数人予約フラグと同じゲート（Pro版 かつ 予約枠の定員機能ON）を REST 書き込みに適用する。
					// メタAPI経由で業務ロジック制約を迂回されるのを防ぐ（読み取りは show_in_rest で別途許可）。
					//
					// NOTE: ここで _vkbm_allow_multiple_guests（保存済み値）は読まない。
					// REST で「複数人予約ON＋料金区分」を同一リクエストで保存する際、メタの処理順序によっては
					// allow フラグ書き込み前に料金区分の auth が走り、stale な保存済み値で誤って拒否され得る（race）。
					// 複数人予約OFFのメニューに区分が混入しても、料金計算側がフルゲート（allow＋Pro＋予約枠の
					// 定員機能ON）を再適用して無害化するため、多層防御は計算側で担保される。
					// #392: 以前は「指名OFF」も条件に含めていたが、指名を使うメニューでも料金区分を
					// 利用できるようにするため外した（Staff_Editor::is_multi_guest_available_for_menu() 参照）。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_multi_guest_available_for_menu( $post_id );
				},
			)
		);

		register_post_meta(
			self::POST_TYPE,
			self::META_STAFF_IDS,
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'array',
						'items'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'context' => array( 'view', 'edit' ),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_staff_ids' ),
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);

		// 「すべてのリソースが担当できる」フラグ（#485）。既定 false ＝個別選択を使う。
		// フロント（app.js）は展開後の候補を REST 計算フィールド vkbm_assignable_staff_ids で
		// 受け取るため、このメタ自体は主に管理画面の表示・保存と REST 書き込みのために公開する。
		register_post_meta(
			self::POST_TYPE,
			self::META_STAFF_ALL,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): bool {
					// REST からは真偽値、管理画面フォームからは '1' / '' で届くため、
					// 'false' などの文字列表現も正しく解釈できる rest_sanitize_boolean() で丸める。
					return rest_sanitize_boolean( $value );
				},
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					// 無料版ではメニュー側の担当設定自体が存在しない（編集画面のメタボックスも
					// 表示しない）ため、REST 経由の書き込みも Pro 版のみに限定する。
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
					return Staff_Editor::is_enabled();
				},
			)
		);

		// 宿泊モードの予約単位・チェックイン／チェックアウト時刻（#570）。
		// 宿泊の機能を使うサイト（Pro 版かつ業種プリセットが宿泊）以外では REST からも書き込めない。
		$lodging_auth_callback = static function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id ) && Industry_Presets::supports( 'lodging' );
		};
		register_post_meta(
			self::POST_TYPE,
			self::META_BOOKING_UNIT,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): string {
					return self::BOOKING_UNIT_NIGHT === $value ? self::BOOKING_UNIT_NIGHT : '';
				},
				'auth_callback'     => $lodging_auth_callback,
			)
		);
		// 泊単位のプランの料金の単位（#572）。1室1泊あたりのときだけ per_room を保存する。
		register_post_meta(
			self::POST_TYPE,
			self::META_NIGHT_PRICE_UNIT,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): string {
					return self::NIGHT_PRICE_UNIT_PER_ROOM === $value ? self::NIGHT_PRICE_UNIT_PER_ROOM : '';
				},
				'auth_callback'     => $lodging_auth_callback,
			)
		);
		// 1室1泊あたりのプランで規定人数を超えた分の追加料金を使うか（#934）。使うときだけ '1' を保存する。
		register_post_meta(
			self::POST_TYPE,
			self::META_NIGHT_EXTRA_GUEST_ENABLED,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): string {
					return '1' === (string) $value ? '1' : '';
				},
				'auth_callback'     => $lodging_auth_callback,
			)
		);
		// 基本料金に含まれる人数（#934）。1 以上の整数。
		register_post_meta(
			self::POST_TYPE,
			self::META_NIGHT_INCLUDED_GUESTS,
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static function ( $value ): int {
					return max( 1, is_numeric( $value ) ? (int) $value : 1 );
				},
				'auth_callback'     => $lodging_auth_callback,
			)
		);
		foreach ( array( self::META_CHECK_IN_TIME, self::META_LATEST_CHECK_IN_TIME, self::META_CHECK_OUT_TIME ) as $time_meta_key ) {
			register_post_meta(
				self::POST_TYPE,
				$time_meta_key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => static function ( $value ): string {
						return self::sanitize_time_value( $value );
					},
					'auth_callback'     => $lodging_auth_callback,
				)
			);
		}
	}

	/**
	 * 時刻文字列（HH:MM）を検証し、不正値は空文字を返す。
	 *
	 * @param mixed $value 入力値。
	 * @return string 正しい HH:MM（00:00〜23:59）ならその値、それ以外は空文字。
	 */
	public static function sanitize_time_value( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( $value );
		return 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : '';
	}

	/**
	 * サブ画像の添付ID配列を保存用に整える。
	 *
	 * 整数化・0以下と重複の除去・画像ではない添付（存在しないIDを含む）の除外を行い、並び順は保つ。
	 *
	 * @param mixed $value 入力値（配列、またはカンマ区切りの文字列）。
	 * @return array<int,int> 並び順を保った添付ID配列。
	 */
	public static function sanitize_gallery_ids( $value ): array {
		// カンマ区切り文字列（hidden 欄の値）も配列として扱う。
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		// 整数化して 0 と重複を除く（先に出たIDを残す）。
		$ids = array();
		foreach ( $value as $raw_id ) {
			$id = is_scalar( $raw_id ) ? absint( $raw_id ) : 0;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		// 画像として扱えない添付を除く。
		return array_values(
			array_filter(
				$ids,
				static function ( int $id ): bool {
					return (bool) wp_attachment_is_image( $id );
				}
			)
		);
	}

	/**
	 * メニューに登録されたサブ画像の添付IDを、並び順どおりに返す。
	 *
	 * 削除済みの添付や画像ではない添付は除く。サブ画像の読み出しはこのメソッドに集約する。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return array<int,int> 並び順を保った添付ID配列（無ければ空配列）。
	 */
	public static function get_gallery_attachment_ids( int $menu_id ): array {
		return self::sanitize_gallery_ids( get_post_meta( $menu_id, self::META_GALLERY_IDS, true ) );
	}

	/**
	 * メニューの予約単位が「泊」として扱われるかを返す（#570）。
	 *
	 * 宿泊の機能を使わないサイトでは、メタが残っていても常に false（時間枠として扱う）。
	 * 宿泊から他の業種へ切り替えても保存値は消さず、ここで効かせないだけにする。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 「泊」なら true。
	 */
	public static function is_night_unit( int $menu_id ): bool {
		if ( $menu_id <= 0 || ! Industry_Presets::supports( 'lodging' ) ) {
			return false;
		}

		return self::BOOKING_UNIT_NIGHT === get_post_meta( $menu_id, self::META_BOOKING_UNIT, true );
	}

	/**
	 * メニューの料金を予約時に表示しないか判定する。
	 *
	 * @param int $menu_id サービスメニューの投稿 ID。
	 * @return bool 料金を表示しない場合 true。
	 */
	public static function is_price_hidden( int $menu_id ): bool {
		return $menu_id > 0 && ! self::is_night_unit( $menu_id ) && (bool) get_post_meta( $menu_id, self::META_HIDE_PRICE, true );
	}

	/**
	 * 泊単位のメニューの料金の単位を返す（#572）。
	 *
	 * 宿泊が有効でない、または泊単位でないメニューでは、メタが残っていても常に1名1泊あたりを返す。
	 * メタが無い・不正値のメニュー（#570 で泊に切り替えたもの）も1名1泊あたりとして扱う。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string NIGHT_PRICE_UNIT_PER_ROOM または NIGHT_PRICE_UNIT_PER_GUEST。
	 */
	public static function get_night_price_unit( int $menu_id ): string {
		if ( ! self::is_night_unit( $menu_id ) ) {
			return self::NIGHT_PRICE_UNIT_PER_GUEST;
		}

		return self::NIGHT_PRICE_UNIT_PER_ROOM === get_post_meta( $menu_id, self::META_NIGHT_PRICE_UNIT, true )
			? self::NIGHT_PRICE_UNIT_PER_ROOM
			: self::NIGHT_PRICE_UNIT_PER_GUEST;
	}

	/**
	 * 保存されている料金の単位を、予約の単位に関わらず返す（#572）。
	 *
	 * 編集画面のラジオの初期選択専用。時間枠へ戻したメニューでも保存済みの選択を返し、
	 * 再保存で選択が消えないようにする。宿泊が有効でなければ常に1名1泊あたり。
	 * 料金計算など実際に使う値は get_night_price_unit() を使う。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string NIGHT_PRICE_UNIT_PER_ROOM または NIGHT_PRICE_UNIT_PER_GUEST。
	 */
	public static function get_stored_night_price_unit( int $menu_id ): string {
		if ( $menu_id <= 0 || ! Industry_Presets::supports( 'lodging' ) ) {
			return self::NIGHT_PRICE_UNIT_PER_GUEST;
		}

		return self::NIGHT_PRICE_UNIT_PER_ROOM === get_post_meta( $menu_id, self::META_NIGHT_PRICE_UNIT, true )
			? self::NIGHT_PRICE_UNIT_PER_ROOM
			: self::NIGHT_PRICE_UNIT_PER_GUEST;
	}

	/**
	 * 泊単位のメニューの料金の単位が「1室1泊あたり」かを返す（#572）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 宿泊が有効な泊単位のメニューで、1室1泊あたりなら true。
	 */
	public static function is_night_price_per_room( int $menu_id ): bool {
		return self::NIGHT_PRICE_UNIT_PER_ROOM === self::get_night_price_unit( $menu_id );
	}

	/**
	 * 「1室1泊あたり」のプランで、規定人数を超えた分の追加料金を使うかを返す（#934）。
	 *
	 * 宿泊が有効な泊単位のメニューで、料金の単位が「1室1泊あたり」かつチェックが入っているときだけ true。
	 * 宿泊以外の業種へ切り替えたときや時間枠・1名1泊あたりのメニューでは、メタが残っていても false（消さずに効かせないだけ）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 追加料金を使うなら true。
	 */
	public static function is_night_extra_guest_fee_enabled( int $menu_id ): bool {
		return self::is_night_price_per_room( $menu_id )
			&& '1' === (string) get_post_meta( $menu_id, self::META_NIGHT_EXTRA_GUEST_ENABLED, true );
	}

	/**
	 * 基本料金に含まれる人数を返す（#934）。保存値が無い・1 未満は 1。
	 *
	 * 追加料金を使うかの判定（is_night_extra_guest_fee_enabled()）は含まない。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return int 基本料金に含まれる人数（1 以上）。
	 */
	public static function get_night_included_guests( int $menu_id ): int {
		$raw = get_post_meta( $menu_id, self::META_NIGHT_INCLUDED_GUESTS, true );

		return max( 1, is_numeric( $raw ) ? (int) $raw : 1 );
	}

	/**
	 * このメニューで複数人一括予約が有効か（許可フラグの実効値）を返す（#831）。
	 *
	 * 1室1泊あたりの泊のプランは、人数が料金に影響しない代わりに「部屋に泊まれる最大人数」までを常に受け付けるため、
	 * 保存済みの許可フラグ（_vkbm_allow_multiple_guests）に関わらず ON として扱う。それ以外のメニューは保存済みの値に従う。
	 * Pro 版・予約枠の定員機能・担当リソースの有無といった他のゲートは含まない（呼び出し側で別に判定する）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 複数人一括予約が有効なら true。
	 */
	public static function is_multi_guest_booking_enabled( int $menu_id ): bool {
		if ( $menu_id <= 0 ) {
			return false;
		}

		// 1ツアーあたりのメニューは人数を入れても料金が変わらないため、許可フラグに関わらず ON として扱う（#1002）。
		return self::is_night_price_per_room( $menu_id )
			|| self::is_price_per_booking( $menu_id )
			|| (bool) get_post_meta( $menu_id, self::META_ALLOW_MULTIPLE_GUESTS, true );
	}

	/**
	 * 時間枠のメニューの料金の単位を、実際に効く値で返す（#1002）。
	 *
	 * 「1ツアーあたり」を返すのは、業種プリセットが「アクティビティ・ツアー」のサイト（Pro 版）で、
	 * 時間枠のメニューに per_booking が保存されているときだけ。それ以外（保存なし・別の業種へ切り替えたあと・
	 * 泊のプラン・無料版）はメタが残っていても「1名あたり」を返す（消さずに効かせないだけにする）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string Booking_Price::UNIT_PER_BOOKING または Booking_Price::UNIT_PER_GUEST。
	 */
	public static function get_price_unit( int $menu_id ): string {
		if ( $menu_id <= 0 || ! Industry_Presets::supports( 'per_booking_price' ) || self::is_night_unit( $menu_id ) ) {
			return Booking_Price::UNIT_PER_GUEST;
		}

		return self::get_stored_price_unit( $menu_id );
	}

	/**
	 * 保存されている時間枠のメニューの料金の単位を、サイトの業種に関わらず返す（#1002）。
	 *
	 * 編集画面のラジオの初期選択専用。別の業種へ切り替えたあとに再保存しても、保存済みの選択が消えないようにする。
	 * 料金計算など実際に使う値は get_price_unit() を使う。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string Booking_Price::UNIT_PER_BOOKING または Booking_Price::UNIT_PER_GUEST。
	 */
	public static function get_stored_price_unit( int $menu_id ): string {
		if ( $menu_id <= 0 ) {
			return Booking_Price::UNIT_PER_GUEST;
		}

		return Booking_Price::normalize_unit( get_post_meta( $menu_id, self::META_PRICE_UNIT, true ) );
	}

	/**
	 * 「1ツアーあたり」のメニューで、規定人数を超えた人数分の追加料金を使うかを返す（#1003）。
	 *
	 * 料金の単位が「1ツアーあたり」（is_price_per_booking()）で、チェックが入っているときだけ true。
	 * 1名あたりへ戻したメニューや別の業種へ切り替えたサイトでは、メタが残っていても false（消さずに効かせないだけ）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 追加料金を使うなら true。
	 */
	public static function is_extra_guest_fee_enabled( int $menu_id ): bool {
		return self::is_price_per_booking( $menu_id )
			&& '1' === (string) get_post_meta( $menu_id, self::META_EXTRA_GUEST_ENABLED, true );
	}

	/**
	 * 予約時に、人数を料金区分ごとの内訳で受け取れるメニューかを、料金の単位の面から返す（#1003）。
	 *
	 * 1名あたりは true。1ツアーあたりは料金区分を使わない（人数にかかわらず基本料金そのまま）が、
	 * 規定人数を超えた人数分の追加料金を使うときだけ、区分を超過1名あたりの追加料金として使うため true。
	 * 複数人一括予約・予約枠の定員・区分の有無といった他のゲートは含まない（呼び出し側で別に判定する）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 料金の単位の面から、料金区分ごとの人数を受け取れるなら true。
	 */
	public static function allows_guest_tier_input( int $menu_id ): bool {
		return ! self::is_price_per_booking( $menu_id ) || self::is_extra_guest_fee_enabled( $menu_id );
	}

	/**
	 * 「1ツアーあたり」のメニューの、基本料金に含まれる人数を返す（#1003）。保存値が無い・1 未満は 1。
	 *
	 * 追加料金を使うかの判定（is_extra_guest_fee_enabled()）は含まない。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return int 基本料金に含まれる人数（1 以上）。
	 */
	public static function get_included_guests( int $menu_id ): int {
		$raw = get_post_meta( $menu_id, self::META_INCLUDED_GUESTS, true );

		return max( 1, is_numeric( $raw ) ? (int) $raw : 1 );
	}

	/**
	 * 時間枠のメニューの料金の単位が「1ツアーあたり」かを返す（#1002）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool アクティビティのサイトで1ツアーあたりに設定されたメニューなら true。
	 */
	public static function is_price_per_booking( int $menu_id ): bool {
		return Booking_Price::is_per_booking( self::get_price_unit( $menu_id ) );
	}

	/**
	 * 「複数人一括予約を許可」の保存値が有効かを返す（#1002）。
	 *
	 * 「1ツアーあたり」のメニューは人数を入れても料金が変わらないため、保存値に関わらず ON として扱う。
	 * 1室1泊あたりの泊のプランを含める is_multi_guest_booking_enabled() とは別に、時間枠の受付判定
	 * （貸し切り・最低申し込み人数）が参照する。Pro 版・予約枠の定員機能・定員2以上といった他のゲートは含まない。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 複数人一括予約の許可が ON なら true。
	 */
	public static function is_allow_multiple_guests_setting_on( int $menu_id ): bool {
		if ( $menu_id <= 0 ) {
			return false;
		}

		return self::is_price_per_booking( $menu_id )
			|| (bool) get_post_meta( $menu_id, self::META_ALLOW_MULTIPLE_GUESTS, true );
	}

	/**
	 * 「貸し切り予約」（最初の予約が入った時点でその枠を貸切にする設定）の保存値が有効かを返す（#1002）。
	 *
	 * 「1ツアーあたり」のメニューは1件の予約＝1ツアーの占有のため、保存値に関わらず ON として扱う。
	 * Pro 版・予約枠の定員機能・複数人一括予約・定員2以上といった他のゲートは含まない（呼び出し側で別に判定する）。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 貸し切り予約の設定が ON なら true。
	 */
	public static function is_exclusive_when_booked_setting_on( int $menu_id ): bool {
		if ( $menu_id <= 0 ) {
			return false;
		}

		return self::is_price_per_booking( $menu_id )
			|| (bool) get_post_meta( $menu_id, self::META_EXCLUSIVE_WHEN_BOOKED, true );
	}

	/**
	 * メニューのチェックイン時刻（HH:MM）を返す。未設定・不正値は既定値。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string
	 */
	public static function get_check_in_time( int $menu_id ): string {
		$value = self::sanitize_time_value( get_post_meta( $menu_id, self::META_CHECK_IN_TIME, true ) );
		return '' !== $value ? $value : self::DEFAULT_CHECK_IN_TIME;
	}

	/**
	 * メニューで実際に使う最終チェックイン時刻（HH:MM）を返す（#1125・#1136）。どれも使えなければ空文字（上限なし）。
	 *
	 * 予約画面の選択肢・空室 API・REST フィールド vkbm_lodging・予約の受付時の検査は、すべてこの値を使う。
	 * 次の順で決める。
	 * 1. プラン自身の値（get_plan_latest_check_in_time()）
	 * 2. 基本設定の値（get_default_latest_check_in_time()）。そのプランのチェックイン時刻より前なら使わない
	 * 3. どちらも無ければ空文字
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string 最終チェックイン時刻（HH:MM）。使える値が無ければ空文字。
	 */
	public static function get_latest_check_in_time( int $menu_id ): string {
		$plan_value = self::get_plan_latest_check_in_time( $menu_id );
		if ( '' !== $plan_value ) {
			return $plan_value;
		}

		$default_value = self::get_default_latest_check_in_time();

		return self::is_latest_check_in_time_usable( $default_value, self::get_check_in_time( $menu_id ) ) ? $default_value : '';
	}

	/**
	 * プランの編集画面で入れた最終チェックイン時刻（HH:MM）だけを返す（#1136）。未設定・不正値は空文字。
	 *
	 * 基本設定の値は含めない。プラン編集画面の初期表示と保存はこの値を使うこと
	 * （実際に使う値を初期表示に出すと、保存したときに基本設定の値がプランへ書き込まれ、以後は基本設定を変えても効かなくなるため）。
	 * チェックイン時刻より前の値も空文字（未設定扱い）にする。管理画面以外（REST API など）から矛盾した値が
	 * 書き込まれても、予約画面のチェックイン予定時刻の選択肢が 0 件にならないようにするため。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string 最終チェックイン時刻（HH:MM）。未設定なら空文字。
	 */
	public static function get_plan_latest_check_in_time( int $menu_id ): string {
		$value = self::sanitize_time_value( get_post_meta( $menu_id, self::META_LATEST_CHECK_IN_TIME, true ) );

		return self::is_latest_check_in_time_usable( $value, self::get_check_in_time( $menu_id ) ) ? $value : '';
	}

	/**
	 * 基本設定の「最終チェックイン時刻（宿泊プラン）」（HH:MM）を返す（#1136）。未設定・不正値は空文字。
	 *
	 * @return string 最終チェックイン時刻（HH:MM）。未設定なら空文字。
	 */
	public static function get_default_latest_check_in_time(): string {
		$settings = ( new Settings_Repository() )->get_settings();

		return self::sanitize_time_value( $settings[ Settings_Repository::KEY_LODGING_LATEST_CHECK_IN_TIME ] ?? '' );
	}

	/**
	 * 基本設定の最終チェックイン時刻が、このプランのチェックイン時刻より前のために使われないかを返す（#1136）。
	 *
	 * プラン自身の値があるとき（基本設定の値をもともと使わないとき）と、基本設定が未設定のときは false。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 基本設定の値がチェックイン時刻より前で使われないなら true。
	 */
	public static function is_default_latest_check_in_time_before_check_in( int $menu_id ): bool {
		return self::is_default_latest_check_in_time_ignored_for( $menu_id, self::get_default_latest_check_in_time() );
	}

	/**
	 * 渡した基本設定の最終チェックイン時刻が、このプランのチェックイン時刻より前のために使われないかを返す（#1136）。
	 *
	 * 複数のプランを続けて判定するとき、基本設定の読み出しをプランごとに繰り返さないよう、値を引数で受け取る。
	 *
	 * @param int    $menu_id       サービスメニューの投稿ID。
	 * @param string $default_value 基本設定の最終チェックイン時刻（HH:MM または空文字）。
	 * @return bool 使われないなら true。プラン自身の値があるとき・基本設定が未設定のときは false。
	 */
	private static function is_default_latest_check_in_time_ignored_for( int $menu_id, string $default_value ): bool {
		if ( '' === $default_value || '' !== self::get_plan_latest_check_in_time( $menu_id ) ) {
			return false;
		}

		return ! self::is_latest_check_in_time_usable( $default_value, self::get_check_in_time( $menu_id ) );
	}

	/**
	 * 基本設定の最終チェックイン時刻がチェックイン時刻より前のために使われない、泊単位のプランの数を返す（#1136）。
	 *
	 * 基本設定の保存後の通知に使う。ゴミ箱と自動下書き以外のプラン（下書き・非公開を含む）を数える。
	 * 宿泊が有効でないサイトでは 0。
	 *
	 * @return int 該当するプランの数。
	 */
	public static function count_night_plans_ignoring_default_latest_check_in_time(): int {
		$default_value = self::get_default_latest_check_in_time();
		if ( ! Industry_Presets::supports( 'lodging' ) || '' === $default_value ) {
			return 0;
		}

		// 泊単位のプランの ID だけを取り出す。
		$menu_ids = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::META_BOOKING_UNIT,
						'value' => self::BOOKING_UNIT_NIGHT,
					),
				),
			)
		);

		// ID だけの取得ではメタが読み込まれず、判定でプランごとにクエリが出るため、一定件数ずつまとめて読み込んでから判定する。
		$count = 0;
		foreach ( array_chunk( array_map( 'intval', $menu_ids ), self::LATEST_CHECK_IN_COUNT_BATCH_SIZE ) as $batch_ids ) {
			update_meta_cache( 'post', $batch_ids );
			foreach ( $batch_ids as $menu_id ) {
				if ( self::is_default_latest_check_in_time_ignored_for( $menu_id, $default_value ) ) {
					++$count;
				}
			}
		}

		return $count;
	}

	/**
	 * 最終チェックイン時刻を、そのプランで使えるかを返す（#1136）。
	 *
	 * 空文字（未設定）と、チェックイン時刻より前の値は使えない。チェックイン時刻と同じ値は使える（選択肢はチェックイン時刻の 1 つだけになる）。
	 * 時刻は HH:MM の固定長のため、文字列のまま大小を比べる。
	 *
	 * @param string $latest_check_in_time 最終チェックイン時刻（HH:MM または空文字）。
	 * @param string $check_in_time        チェックイン時刻（HH:MM）。
	 * @return bool 使えるなら true。
	 */
	private static function is_latest_check_in_time_usable( string $latest_check_in_time, string $check_in_time ): bool {
		return '' !== $latest_check_in_time && $latest_check_in_time >= $check_in_time;
	}

	/**
	 * メニューのチェックアウト時刻（最終宿泊日の翌日の HH:MM）を返す。未設定・不正値は既定値。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return string
	 */
	public static function get_check_out_time( int $menu_id ): string {
		$value = self::sanitize_time_value( get_post_meta( $menu_id, self::META_CHECK_OUT_TIME, true ) );
		return '' !== $value ? $value : self::DEFAULT_CHECK_OUT_TIME;
	}

	/**
	 * リビジョンに保存・復元するメタキーの一覧を返す。
	 *
	 * サービスメニューの設定値（料金・所要時間・スタッフ等）はすべてカスタムメタで管理しているため、
	 * リビジョンへ含めないとタイトル・本文のみが記録され、設定値の履歴が残らない。
	 * ここに列挙したキーは WordPress の標準リビジョン機構（WP 6.4 以降）によって
	 * 保存時にリビジョンへコピーされ、復元時に投稿へ書き戻される。
	 *
	 * 廃止済みのメタ（_vkbm_max_guests_per_booking）と旧仕様の互換用メタ（_vkbm_online_available）は
	 * 保存時に削除されるため、リビジョン対象には含めない。
	 *
	 * @return array<int, string> リビジョン対象のメタキー。
	 */
	public function get_revisioned_meta_keys(): array {
		return array(
			'_vkbm_base_price',
			self::META_DISABLE_NOMINATION_FEE,
			self::META_DISABLE_NOMINATION,
			self::META_MAX_CAPACITY,
			self::META_MIN_CAPACITY,
			self::META_ALLOW_MULTIPLE_GUESTS,
			self::META_GUESTS_COUNT_LABEL,
			self::META_GUESTS_UNIT_LABEL,
			self::META_EXCLUSIVE_WHEN_BOOKED,
			self::META_EXCLUSIVE_USER_SELECTABLE,
			self::META_EXCLUSIVE_FEE_PER_PERSON,
			self::META_EXCLUSIVE_FEE_EXEMPT_GUESTS,
			self::META_PRICE_TIERS,
			self::META_HIDE_PRICE,
			self::META_STAFF_IDS,
			self::META_STAFF_ALL,
			self::META_GALLERY_IDS,
			'_vkbm_catch_copy',
			'_vkbm_internal_memo',
			'_vkbm_duration_minutes',
			'_vkbm_buffer_after_minutes',
			'_vkbm_reservation_deadline_hours',
			'_vkbm_max_advance_booking_days',
			self::META_RESERVATION_DAY_TYPE,
			Service_Period::META_START,
			Service_Period::META_END,
			Service_Period::META_MODE,
			'_vkbm_online_unavailable',
			'_vkbm_is_archived',
			'_vkbm_keep_ended_in_list',
			'_vkbm_use_detail_page',
			self::META_OTHER_CONDITIONS,
			'_vkbm_fixed_start_times',
			self::META_BOOKING_UNIT,
			self::META_PRICE_UNIT,
			self::META_EXTRA_GUEST_ENABLED,
			self::META_INCLUDED_GUESTS,
			self::META_NIGHT_PRICE_UNIT,
			self::META_NIGHT_EXTRA_GUEST_ENABLED,
			self::META_NIGHT_INCLUDED_GUESTS,
			self::META_NIGHT_PRICE_PRE_HOLIDAY,
			self::META_NIGHT_PRICE_SPECIAL,
			self::META_CHECK_IN_TIME,
			self::META_LATEST_CHECK_IN_TIME,
			self::META_CHECK_OUT_TIME,
		);
	}

	/**
	 * サービスメニューのカスタムメタをリビジョン対象に追加する。
	 *
	 * `wp_post_revision_meta_keys` フィルターのコールバック。対象投稿タイプが
	 * サービスメニューのときのみ、このプラグインのメタキーを既存リストへ追加する。
	 *
	 * @param array<int, string> $keys      現在のリビジョン対象メタキー。
	 * @param string             $post_type 対象の投稿タイプ。
	 * @return array<int, string> 追加後のメタキー一覧（重複は排除）。
	 */
	public function filter_revision_meta_keys( array $keys, string $post_type ): array {
		// 対象外の投稿タイプでは何も変更しない。
		if ( self::POST_TYPE !== $post_type ) {
			return $keys;
		}

		// 既存のキーと統合し、重複を除いて返す。
		return array_values( array_unique( array_merge( $keys, $this->get_revisioned_meta_keys() ) ) );
	}

	/**
	 * Register REST-exposed fields for menu group ordering.
	 */
	public function register_rest_fields(): void {
		$cache = array();
		foreach ( array( 'guests_count_label', 'guests_unit_label' ) as $field ) {
			register_rest_field(
				self::POST_TYPE,
				'vkbm_' . $field,
				array(
					'get_callback' => static function ( array $post ) use ( $field, &$cache ): string {
						$id = (int) $post['id'];
						if ( ! isset( $cache[ $id ] ) ) {
							$cache[ $id ] = self::resolve_menu_guests_labels( $id );
						}
						return $cache[ $id ][ $field ];
					},
					'schema'       => array(
						'type'     => 'string',
						'context'  => array( 'view', 'edit' ),
						'readonly' => true,
					),
				)
			);
		}
		// 公開側はメタの生値ではなく、泊単位の例外を含む共通判定を読む。
		register_rest_field(
			self::POST_TYPE,
			'price_hidden',
			array(
				'get_callback' => static function ( $object ): bool {
					return self::is_price_hidden( (int) $object['id'] );
				},
				'schema'       => array(
					'type'    => 'boolean',
					'context' => array( 'view', 'edit' ),
				),
			)
		);
		register_rest_field(
			self::POST_TYPE,
			'vkbm_menu_group',
			array(
				'get_callback' => array( $this, 'get_menu_group_rest_field' ),
				'schema'       => array(
					'description' => __( 'Primary service menu group information.', 'vk-booking-manager' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
					'properties'  => array(
						'id'    => array( 'type' => 'integer' ),
						'name'  => array( 'type' => 'string' ),
						'order' => array( 'type' => 'integer' ),
					),
				),
			)
		);

		// 指名を使うメニューの最低申し込み人数（受付制限、#393）を読み取り専用フィールドとして公開する。
		// フロント（app.js）は自前で適用条件（指名可否・複数人一括予約・予約枠の定員機能ON・定員2以上）を
		// 再計算せず、この値をそのまま使う。これにより、フロントがサイト全体の「予約枠の定員機能」
		// スイッチ（Staff_Editor::is_slot_capacity_enabled()）を見落として、サーバー側では実効0のはずの
		// 下限がフロントにだけ残り予約できなくなる不整合（安藤レビュー指摘）を防ぐ。判定条件は
		// Availability_Service::get_menu_nomination_min_guests() の1箇所に集約する。
		register_rest_field(
			self::POST_TYPE,
			'vkbm_nomination_min_guests',
			array(
				'get_callback' => array( $this, 'get_nomination_min_guests_rest_field' ),
				'schema'       => array(
					'description' => __( 'Minimum number of guests required to book this menu when staff nomination is used (0 = no restriction).', 'vk-booking-manager' ),
					'type'        => 'integer',
					'context'     => array( 'view', 'edit' ),
					'default'     => 0,
					'minimum'     => 0,
				),
			)
		);

		// 時間枠のメニューの、実際に効く料金の単位（#1002）。画面は業種プリセットの判定を自前で持たず、この値を使う。
		register_rest_field(
			self::POST_TYPE,
			'vkbm_price_unit',
			array(
				'get_callback' => static function ( array $post ): string {
					return self::get_price_unit( isset( $post['id'] ) ? (int) $post['id'] : 0 );
				},
				'schema'       => array(
					'description' => __( 'Price unit of the menu that is in effect on this site (per_guest or per_booking).', 'vk-booking-manager' ),
					'type'        => 'string',
					'enum'        => array( Booking_Price::UNIT_PER_GUEST, Booking_Price::UNIT_PER_BOOKING ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			)
		);

		// 「1ツアーあたり」の規定人数を超えた分の追加料金（#1003）。画面は設定の判定を自前で持たず、この値を使う。
		register_rest_field(
			self::POST_TYPE,
			'vkbm_extra_guest_fee',
			array(
				'get_callback' => static function ( array $post ): array {
					return self::get_extra_guest_fee_rest_value( isset( $post['id'] ) ? (int) $post['id'] : 0 );
				},
				'schema'       => array(
					'description' => __( 'Extra guest fee of the per-tour menu that is in effect on this site (enabled and the number of guests included in the basic price).', 'vk-booking-manager' ),
					'type'        => 'object',
					'properties'  => array(
						'enabled'         => array( 'type' => 'boolean' ),
						'included_guests' => array( 'type' => 'integer' ),
					),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			)
		);

		// 泊単位のプランの予約画面に必要な情報（#575）。泊単位でないメニュー・宿泊が有効でないサイトは null。
		register_rest_field(
			self::POST_TYPE,
			'vkbm_lodging',
			array(
				'get_callback' => array( $this, 'get_lodging_rest_field' ),
				'schema'       => array(
					'description' => __( 'Reservation screen settings for a plan billed per night (null when the menu is not billed per night).', 'vk-booking-manager' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			)
		);

		// メニューを実際に担当できるリソースID配列（#485）。「すべてのリソースが担当できる」
		// フラグを公開中の全リソースへ展開した結果を読み取り専用で返す。フロント（app.js の
		// extractAssignableStaffIds）は meta._vkbm_staff_ids より先にこの値を使い、
		// 「すべて」の展開ロジックをフロントで二重実装しない。判定は
		// Service_Menu_Post_Type::get_assignable_staff_ids() の1か所に集約する。
		register_rest_field(
			self::POST_TYPE,
			'vkbm_assignable_staff_ids',
			array(
				'get_callback' => array( $this, 'get_assignable_staff_ids_rest_field' ),
				'schema'       => array(
					'description' => __( 'IDs of the resources (staff) that can be in charge of this menu, with "all resources" expanded to the published resources.', 'vk-booking-manager' ),
					'type'        => 'array',
					'items'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			)
		);
	}

	/**
	 * メニューに適用する数量の表記を返す。
	 *
	 * @param int $menu_id メニューID。
	 * @return array{guests_count_label: string, guests_unit_label: string} 表示用の見出しと単位。
	 */
	public static function resolve_menu_guests_labels( int $menu_id ): array {
		$labels = array(
			'guests_count_label' => vkbm_get_guests_count_label(),
			'guests_unit_label'  => vkbm_get_guests_unit_label(),
		);
		if ( ! Staff_Editor::is_multi_guest_available_for_menu( $menu_id ) || self::is_night_unit( $menu_id ) ) {
			return $labels;
		}
		foreach ( array(
			'guests_count_label' => self::META_GUESTS_COUNT_LABEL,
			'guests_unit_label'  => self::META_GUESTS_UNIT_LABEL,
		) as $key => $meta_key ) {
			if ( metadata_exists( 'post', $menu_id, $meta_key ) ) {
				$labels[ $key ] = (string) get_post_meta( $menu_id, $meta_key, true );
			}
		}
		return $labels;
	}

	/**
	 * 予約時点の数量の表記を返す。メニューの現在値は参照しない。
	 *
	 * @param int $booking_id 予約ID。
	 * @return array{guests_count_label: string, guests_unit_label: string} 表示用の見出しと単位。
	 */
	public static function resolve_booking_guests_labels( int $booking_id ): array {
		$labels = array(
			'guests_count_label' => vkbm_get_guests_count_label(),
			'guests_unit_label'  => vkbm_get_guests_unit_label(),
		);
		foreach ( array(
			'guests_count_label' => self::META_BOOKING_GUESTS_COUNT_LABEL,
			'guests_unit_label'  => self::META_BOOKING_GUESTS_UNIT_LABEL,
		) as $key => $meta_key ) {
			if ( metadata_exists( 'post', $booking_id, $meta_key ) ) {
				$labels[ $key ] = (string) get_post_meta( $booking_id, $meta_key, true );
			}
		}
		return $labels;
	}

	/**
	 * 個別指定がある項目だけを予約に固定する。
	 *
	 * @param int $booking_id 予約ID。
	 * @param int $menu_id メニューID。
	 * @return void
	 */
	public static function save_booking_guests_labels( int $booking_id, int $menu_id ): void {
		foreach ( array(
			self::META_GUESTS_COUNT_LABEL => self::META_BOOKING_GUESTS_COUNT_LABEL,
			self::META_GUESTS_UNIT_LABEL  => self::META_BOOKING_GUESTS_UNIT_LABEL,
		) as $menu_key => $booking_key ) {
			if ( $menu_id > 0 && Staff_Editor::is_multi_guest_available_for_menu( $menu_id ) && ! self::is_night_unit( $menu_id ) && metadata_exists( 'post', $menu_id, $menu_key ) ) {
				update_post_meta( $booking_id, $booking_key, get_post_meta( $menu_id, $menu_key, true ) );
			} else {
				delete_post_meta( $booking_id, $booking_key );
			}
		}
	}

	/**
	 * REST レスポンス用に、「1ツアーあたり」の追加料金の実効値を返す（#1003）。
	 *
	 * 追加料金を使うのに料金区分（超過1名あたりの単価）が1件も無いメニューは、予約画面に区分ごとの人数欄が出ず
	 * 追加料金が加算されないため、使わない扱い（enabled = false）にする。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return array{enabled: bool, included_guests: int} 追加料金を使うか、基本料金に含まれる人数。
	 */
	public static function get_extra_guest_fee_rest_value( int $menu_id ): array {
		$is_enabled = self::is_extra_guest_fee_enabled( $menu_id )
			&& Price_Tiers::has_tiers( get_post_meta( $menu_id, '_vkbm_price_tiers', true ) );

		return array(
			'enabled'         => $is_enabled,
			'included_guests' => self::get_included_guests( $menu_id ),
		);
	}

	/**
	 * REST レスポンス用に、泊単位のプランの予約画面に必要な情報を返す（#575）。
	 *
	 * 泊単位のプランかの判定は is_night_unit() だけを通す（宿泊が有効でないサイト・時間枠のメニューは null）。
	 * 予約画面（app.js）はこの値が null かどうかで、宿泊用の画面に切り替えるかを決める。
	 *
	 * @param array<string, mixed> $post REST post data.
	 * @return array{max_guests: int, guest_tiers: array<int, array{label: string, price: int}>, price_unit: string, extra_guest_fee: bool, included_guests: int, base_price: int, has_variable_rate: bool, lowest_price: int, check_in_time: string, latest_check_in_time: string, check_out_time: string}|null 泊単位のプランの情報。泊単位でなければ null。
	 */
	public function get_lodging_rest_field( array $post ): ?array {
		$post_id = isset( $post['id'] ) ? (int) $post['id'] : 0;
		if ( ! self::is_night_unit( $post_id ) ) {
			return null;
		}

		$max_guests  = Lodging_Booking::get_guest_limit( $post_id );
		$guest_tiers = Lodging_Booking::get_menu_price_tiers( $post_id, $max_guests );
		$base_price  = (int) get_post_meta( $post_id, '_vkbm_base_price', true );

		// カードの料金行は1回だけ計算し、「〜」の有無と最安の金額の両方に使う。
		$price_summary = self::summarize_menu_price_rows( Lodging_Price_Display::get_menu_price_rows( $post_id ), $base_price );

		return array(
			'max_guests'           => $max_guests,
			'guest_tiers'          => $guest_tiers,
			'price_unit'           => self::get_night_price_unit( $post_id ),
			// 規定人数を超えた分の追加料金を使うか、基本料金に含まれる人数（#934）。区分（guest_tiers）が1件も無いときは追加料金を使わない扱い。
			'extra_guest_fee'      => self::is_night_extra_guest_fee_enabled( $post_id ) && array() !== $guest_tiers,
			'included_guests'      => self::get_night_included_guests( $post_id ),
			'base_price'           => $base_price,
			// 休前日・特定日の料金が平日と違う金額か、その場合の最安の金額。メニューのカードの「〜」の判定と金額（#738）と同じ値にそろえる。
			'has_variable_rate'    => $price_summary['has_variable_rate'],
			'lowest_price'         => $price_summary['lowest_price'],
			'check_in_time'        => self::get_check_in_time( $post_id ),
			// 最終チェックイン時刻（#1125）。未設定なら空文字。
			'latest_check_in_time' => self::get_latest_check_in_time( $post_id ),
			'check_out_time'       => self::get_check_out_time( $post_id ),
		);
	}

	/**
	 * メニューのカードの料金行から、日によって料金が変わるかと最安の金額を求める。
	 *
	 * 行が1つでも「〜」付き（is_from）なら変わるとみなし、最安は全行の金額の最小値。行が無い（年中同じ料金）ときは基本料金を返す。
	 *
	 * @param array<int, array{label: string, price: int, is_from: bool}> $rows       Lodging_Price_Display::get_menu_price_rows() の結果。
	 * @param int                                                         $base_price 基本料金（平日）。
	 * @return array{has_variable_rate: bool, lowest_price: int} 日によって変わるか、最安の金額。
	 */
	private static function summarize_menu_price_rows( array $rows, int $base_price ): array {
		$has_variable_rate = false;
		$prices            = array();
		foreach ( $rows as $row ) {
			$has_variable_rate = $has_variable_rate || ! empty( $row['is_from'] );
			$prices[]          = (int) $row['price'];
		}

		return array(
			'has_variable_rate' => $has_variable_rate,
			'lowest_price'      => array() === $prices ? $base_price : min( $prices ),
		);
	}

	/**
	 * REST レスポンス用に、メニューを担当できるリソースID配列を返す（#485）。
	 *
	 * @param array<string, mixed> $post REST post data.
	 * @return array<int> 担当できるリソースID配列（「すべて」は公開中の全リソースへ展開済み）。
	 */
	public function get_assignable_staff_ids_rest_field( array $post ): array {
		$post_id = isset( $post['id'] ) ? (int) $post['id'] : 0;
		if ( $post_id <= 0 ) {
			return array();
		}

		return self::get_assignable_staff_ids( $post_id );
	}

	/**
	 * REST レスポンス用に、指名を使うメニューの最低申し込み人数を解決する。
	 *
	 * 指名を使うメニューの最低申し込み人数（受付制限）を Availability_Service に委譲して返す。
	 * 表示専用の最少催行人数（get_menu_min_capacity）とは別の取得経路であることに注意。
	 *
	 * @param array<string, mixed> $post REST post data.
	 * @return int 最低申し込み人数（0=制限なし）。
	 */
	public function get_nomination_min_guests_rest_field( array $post ): int {
		$post_id = isset( $post['id'] ) ? (int) $post['id'] : 0;
		if ( $post_id <= 0 ) {
			return 0;
		}

		$menu_post = get_post( $post_id );
		if ( ! $menu_post instanceof WP_Post ) {
			return 0;
		}

		return $this->get_availability_service()->get_menu_nomination_min_guests( $menu_post );
	}

	/**
	 * Availability_Service のインスタンスを遅延生成して返す。
	 *
	 * 初回呼び出し時にのみ生成し、以降は使い回す（安藤レビュー指摘：REST レスポンスの
	 * メニュー1件ごとに新規生成すると、予約ブロックの `per_page: 100` 取得で
	 * 1リクエストあたり最大100個生成されてしまうため）。
	 *
	 * @return Availability_Service
	 */
	private function get_availability_service(): Availability_Service {
		if ( null === $this->availability_service ) {
			$this->availability_service = new Availability_Service();
		}

		return $this->availability_service;
	}

	/**
	 * Resolve the primary group term for REST responses.
	 *
	 * @param array<string, mixed> $post REST post data.
	 * @return array<string, mixed>|null
	 */
	public function get_menu_group_rest_field( array $post ): ?array {
		$post_id = isset( $post['id'] ) ? (int) $post['id'] : 0;
		if ( $post_id <= 0 ) {
			return null;
		}

		$terms = get_the_terms( $post_id, self::TAXONOMY_GROUP );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return null;
		}

		$primary = self::resolve_primary_group_term( $terms );
		if ( ! $primary ) {
			return null;
		}

		return array(
			'id'    => (int) $primary->term_id,
			'name'  => (string) $primary->name,
			'order' => self::get_group_order_value( (int) $primary->term_id ),
		);
	}

	/**
	 * Sort service menus by group order and menu order.
	 *
	 * @param array<int, WP_Post> $posts Service menu posts.
	 * @return array<int, WP_Post>
	 */
	public static function sort_menus_by_group( array $posts ): array {
		$posts = array_values( $posts );
		$index = array();

		foreach ( $posts as $post ) {
			$terms   = get_the_terms( $post, self::TAXONOMY_GROUP );
			$primary = ( empty( $terms ) || is_wp_error( $terms ) )
				? null
				: self::resolve_primary_group_term( $terms );

			$index[ $post->ID ] = array(
				'group_order' => $primary ? self::get_group_order_value( (int) $primary->term_id ) : PHP_INT_MAX,
				'group_name'  => $primary ? (string) $primary->name : '',
				'has_group'   => $primary ? 1 : 0,
				'menu_order'  => (int) $post->menu_order,
				'title'       => (string) $post->post_title,
			);
		}

		usort(
			$posts,
			static function ( WP_Post $a, WP_Post $b ) use ( $index ): int {
				$meta_a = $index[ $a->ID ] ?? null;
				$meta_b = $index[ $b->ID ] ?? null;

				if ( ! $meta_a || ! $meta_b ) {
					return 0;
				}

				if ( $meta_a['group_order'] !== $meta_b['group_order'] ) {
					return $meta_a['group_order'] <=> $meta_b['group_order'];
				}

				if ( $meta_a['has_group'] !== $meta_b['has_group'] ) {
					return $meta_a['has_group'] > $meta_b['has_group'] ? -1 : 1;
				}

				$group_name_compare = strcmp( $meta_a['group_name'], $meta_b['group_name'] );
				if ( 0 !== $group_name_compare ) {
					return $group_name_compare;
				}

				if ( $meta_a['menu_order'] !== $meta_b['menu_order'] ) {
					return $meta_a['menu_order'] <=> $meta_b['menu_order'];
				}

				return strcmp( $meta_a['title'], $meta_b['title'] );
			}
		);

		return $posts;
	}

	/**
	 * Pick primary group term based on stored order (fallback: name).
	 *
	 * @param array<int, mixed> $terms Term list.
	 * @return object|null
	 */
	private static function resolve_primary_group_term( array $terms ): ?object {
		usort(
			$terms,
			static function ( $a, $b ): int {
				$order_a = self::get_group_order_value( (int) $a->term_id );
				$order_b = self::get_group_order_value( (int) $b->term_id );

				if ( $order_a !== $order_b ) {
					return $order_a <=> $order_b;
				}

				return strcmp( (string) $a->name, (string) $b->name );
			}
		);

		return $terms[0] ?? null;
	}

	/**
	 * Get group order value (smaller comes first).
	 *
	 * @param int $term_id Term ID.
	 * @return int
	 */
	private static function get_group_order_value( int $term_id ): int {
		$value = (string) get_term_meta( $term_id, Term_Order_Manager::META_KEY, true );
		$value = trim( $value );

		if ( '' === $value || ! is_numeric( $value ) ) {
			return PHP_INT_MAX;
		}

		return (int) $value;
	}

	/**
	 * Sanitize stored price meta.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public function sanitize_price_meta( $value ): int {
		if ( is_numeric( $value ) ) {
			$int_value = (int) $value;
			return $int_value > 0 ? $int_value : 0;
		}

		return 0;
	}

	/**
	 * Capability map for the post type.
	 *
	 * @return array<string, string>
	 */
	private function get_post_type_capabilities(): array {
		return array(
			'edit_post'              => Capabilities::MANAGE_SERVICE_MENUS,
			'read_post'              => Capabilities::VIEW_SERVICE_MENUS,
			'delete_post'            => Capabilities::MANAGE_SERVICE_MENUS,
			'edit_posts'             => Capabilities::MANAGE_SERVICE_MENUS,
			'edit_others_posts'      => Capabilities::MANAGE_SERVICE_MENUS,
			'publish_posts'          => Capabilities::MANAGE_SERVICE_MENUS,
			'read_private_posts'     => Capabilities::VIEW_SERVICE_MENUS,
			'delete_posts'           => Capabilities::MANAGE_SERVICE_MENUS,
			'delete_private_posts'   => Capabilities::MANAGE_SERVICE_MENUS,
			'delete_published_posts' => Capabilities::MANAGE_SERVICE_MENUS,
			'delete_others_posts'    => Capabilities::MANAGE_SERVICE_MENUS,
			'edit_private_posts'     => Capabilities::MANAGE_SERVICE_MENUS,
			'edit_published_posts'   => Capabilities::MANAGE_SERVICE_MENUS,
			'create_posts'           => Capabilities::MANAGE_SERVICE_MENUS,
		);
	}
}
