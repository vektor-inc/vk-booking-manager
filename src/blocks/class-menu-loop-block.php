<?php
/**
 * Registers and renders the service menu loop block.
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Availability\Availability_Service;
use VKBookingManager\Availability\Menu_Date_Filter;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Multilingual\Service_Menu_Texts;
use VKBookingManager\Common\Booking_Price_Display;
use VKBookingManager\Common\Public_Price_Display;
use VKBookingManager\Common\Lodging_Price_Display;
use VKBookingManager\Common\Price_Tiers;
use VKBookingManager\Common\Reservation_Day;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\PostTypes\Service_Menu_Detail_Link;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\ProviderSettings\Settings_Sanitizer;
use VKBookingManager\Resources\Resource_Tag_Taxonomy;
use VKBookingManager\Staff\Staff_Editor;
use WP_Block;
use WP_Post;
use WP_Query;
use function array_intersect;
use function array_map;
use function current_user_can;
use function generate_block_asset_handle;
use function wp_enqueue_script;
use function wp_localize_script;
use function wp_register_script;
use function sanitize_key;
use function wp_set_script_translations;
use function vkbm_get_menu_label_text;

/**
 * Registers and renders the service menu loop block.
 */
class Menu_Loop_Block {
	private const METADATA_PATH                    = 'build/blocks/menu-loop';
	public const REQUEST_KEY                       = 'vkbm_menu_search';
	private const META_USE_DETAIL_PAGE             = '_vkbm_use_detail_page';
	private const TERM_ORDER_META_KEY              = 'vkbm_term_order';
	private const TERM_GROUP_DISPLAY_MODE_META_KEY = 'vkbm_menu_group_display_mode';

	/**
	 * メニューカードの「担当できる〇〇」ラベル（取得済みの結果。未取得は null）。
	 *
	 * @var string|null
	 */
	private $resource_label_menu = null;

	/**
	 * カード表示のアイキャッチ画像に付けるクラス名。
	 *
	 * 本文のタグ処理（the_content など）でコアが sizes="auto" を付け直したときに、対象の画像を見分けるために使う。
	 */
	public const CARD_IMAGE_CLASS = 'vkbm-menu-loop__card-image';

	/**
	 * カード表示のアイキャッチ画像の sizes 属性。
	 *
	 * 注意: 600px は assets/scss/_breakpoints.scss の $vkbm-bp-front-sm（-0.02px 手前までが 599.98px）と互いに揃えること。
	 * 600px 未満はカードが縦積みになり、画像は横幅いっぱい・高さは画像の縦横比のままになるため 100vw を指定する。
	 * 600px 以上でも、列数が多くカードの内側の幅が 480px 未満のときは縦積みになり、画像はカードの内側いっぱい（480px 未満）に広がる。
	 * カードの内側の幅が 480px 以上のときは画像枠が幅 240px 以下で、高さはカード本文に合わせて伸びる。
	 * object-fit: cover で縦長の枠を埋めても画質が落ちないよう、どちらの場合も枠の幅以上になる 480px を指定する。
	 */
	private const CARD_IMAGE_SIZES = '(max-width: 599.98px) 100vw, 480px';

	/**
	 * Settings repository.
	 *
	 * @var Settings_Repository
	 */
	private $settings_repository;

	/**
	 * Provider settings cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private $provider_settings = null;

	/**
	 * 予約ボタンの共通描画ヘルパー。
	 *
	 * @var Reservation_Button_Renderer
	 */
	private $reservation_button_renderer;

	/**
	 * 「詳細を見る」等のリンク先を決めるヘルパー（#635）。
	 *
	 * @var Service_Menu_Detail_Link
	 */
	private $detail_link;

	/**
	 * Whether blocks are registered.
	 *
	 * @var bool
	 */
	private static bool $block_registered = false;

	/**
	 * 絞り込み検索の日付指定で、予約できるメニューを判定するヘルパー（初回利用時に生成）。
	 *
	 * @var Menu_Date_Filter|null
	 */
	private ?Menu_Date_Filter $menu_date_filter = null;

	/**
	 * Constructor.
	 *
	 * @param Settings_Repository|null         $settings_repository         Provider settings repository.
	 * @param Reservation_Button_Renderer|null $reservation_button_renderer 予約ボタンの共通描画ヘルパー。
	 * @param Service_Menu_Detail_Link|null    $detail_link                 詳細ページのリンク先を決めるヘルパー。省略時は基本設定から生成する。
	 */
	public function __construct( ?Settings_Repository $settings_repository = null, ?Reservation_Button_Renderer $reservation_button_renderer = null, ?Service_Menu_Detail_Link $detail_link = null ) {
		$this->settings_repository         = $settings_repository ?? new Settings_Repository();
		$this->reservation_button_renderer = $reservation_button_renderer ?? new Reservation_Button_Renderer( $this->settings_repository );
		$this->detail_link                 = $detail_link ?? new Service_Menu_Detail_Link( $this->settings_repository );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'localize_editor_menu_labels' ) );
		add_filter( 'wp_content_img_tag', array( $this, 'filter_card_image_tag' ) );
	}

	/**
	 * ブロック設定で使うメニューの呼び方の基本値を渡す。
	 *
	 * @return void
	 */
	public function localize_editor_menu_labels(): void {
		$handle = generate_block_asset_handle( 'vk-booking-manager/menu-loop', 'editorScript' );
		if ( ! wp_script_is( $handle, 'registered' ) ) {
			return;
		}
		wp_localize_script(
			$handle,
			'vkbmAdminMenuLabels',
			array(
				'menuLabel'       => vkbm_get_custom_base_menu_label(),
				'menuLabelPlural' => vkbm_get_custom_base_menu_label_plural(),
			)
		);
	}

	/**
	 * 本文のタグ処理でカード画像に付け直された sizes="auto" を取り除く。
	 *
	 * ブロックの出力は the_content などの本文のタグ処理（wp_filter_content_tags）を通る。
	 * その処理でコアが遅延読み込みの画像に sizes="auto" を付け直すため、カード画像に限って取り除く。
	 *
	 * @param mixed $filtered_image img タグの HTML。
	 * @return mixed カード画像なら auto を取り除いた img タグの HTML。それ以外は受け取った値をそのまま返す。
	 */
	public function filter_card_image_tag( $filtered_image ) {
		// 他のフィルターで文字列以外に変えられている場合は触らない。
		if ( ! is_string( $filtered_image ) ) {
			return $filtered_image;
		}

		// 本文中のすべての画像で呼ばれるため、クラス名を含まない画像は文字列の判定だけで早めに返す。
		if ( ! str_contains( $filtered_image, self::CARD_IMAGE_CLASS ) ) {
			return $filtered_image;
		}

		return VKBM_Helper::remove_img_auto_sizes( $filtered_image );
	}

	/**
	 * Register block metadata.
	 */
	public function register_block(): void {
		// Prevent duplicate registration in test environments.
		if ( self::$block_registered ) {
			return;
		}

		$metadata_path = VKBM_PLUGIN_DIR_PATH . self::METADATA_PATH;

		register_block_type_from_metadata(
			$metadata_path,
			array(
				'render_callback' => array( $this, 'render_block' ),
			)
		);
		$this->register_script_translations( 'vk-booking-manager/menu-loop', array( 'editorScript' ) );

		self::$block_registered = true;
	}

	/**
	 * Render the loop output.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param string              $content    Saved content (unused).
	 * @param WP_Block|null       $block      Block instance (unused).
	 *
	 * @return string
	 */
	public function render_block( array $attributes, string $content = '', ?WP_Block $block = null ): string { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		$loop_id = $this->sanitize_identifier( $attributes['loopId'] ?? '' );
		if ( '' === $loop_id ) {
			return $this->render_notice( __( 'Menu loop ID has not been set. Please check your ID.', 'vk-booking-manager' ) );
		}

		$query = new WP_Query( $this->build_query_args( $attributes, $loop_id ) );

		if ( ! $query->have_posts() ) {
			$message = trim( (string) ( $attributes['emptyMessage'] ?? '' ) );
			if ( '' === $message ) {
				$message = vkbm_get_menu_label_text(
					__( 'No service menus matching the criteria were found.', 'vk-booking-manager' ),
					/* translators: %s: menu term set in the settings, plural (e.g. Plans). */
					__( 'No %s matching the criteria were found.', 'vk-booking-manager' ),
					array(),
					true
				);
			}

			return $this->render_empty_state( $message, $loop_id, $attributes );
		}

		$posts = array();
		while ( $query->have_posts() ) {
			$query->the_post();
			$post = get_post();
			if ( $post instanceof WP_Post ) {
				$posts[] = $post;
			}
		}
		wp_reset_postdata();
		$this->prime_gallery_attachment_caches( $posts );
		$this->prime_assigned_staff_post_caches( $posts );

		$style_attr   = $this->build_wrapper_style( $attributes );
		$mode         = $this->normalize_display_mode( (string) ( $attributes['displayMode'] ?? 'card' ) );
		$items_markup = $this->render_grouped_items( $posts, $attributes );

		return sprintf(
			'<div class="vkbm-menu-loop vkbm-menu-loop--mode-%4$s wp-block-vk-booking-manager-menu-loop" data-loop-id="%1$s"%2$s><div class="vkbm-menu-loop__list vkbm-menu-loop__list--%4$s">%3$s</div></div>',
			esc_attr( $loop_id ),
			$style_attr,
			$items_markup,
			esc_attr( $mode )
		);
	}

	/**
	 * Register block script translations from the plugin languages directory.
	 *
	 * プラグインの languages ディレクトリからブロックスクリプトの翻訳を登録します。
	 *
	 * @param string            $block_name Block name.
	 * @param array<int,string> $fields Script fields.
	 * @return void
	 */
	private function register_script_translations( string $block_name, array $fields ): void {
		if ( ! function_exists( 'wp_set_script_translations' ) ) {
			return;
		}

		$translation_path = VKBM_PLUGIN_DIR_PATH . 'languages';

		foreach ( $fields as $field ) {
			$handle = $this->resolve_script_handle( $block_name, $field );
			if ( $handle ) {
				wp_set_script_translations( $handle, 'vk-booking-manager', $translation_path );
			}
		}
	}

	/**
	 * Resolve a block script handle without relying on core helpers.
	 *
	 * コアのヘルパーに依存せずブロックスクリプトのハンドルを解決します。
	 *
	 * @param string $block_name Block name.
	 * @param string $field Script field.
	 * @return string
	 */
	private function resolve_script_handle( string $block_name, string $field ): string {
		if ( function_exists( 'generate_block_asset_handle' ) ) {
			return (string) generate_block_asset_handle( $block_name, $field );
		}

		$base = str_replace( '/', '-', $block_name );

		switch ( $field ) {
			case 'editorScript':
				return $base . '-editor-script';
			case 'viewScript':
				return $base . '-view-script';
			case 'script':
				return $base . '-script';
			default:
				return $base . '-' . sanitize_key( $field );
		}
	}

	/**
	 * Render items grouped by the service menu group taxonomy.
	 *
	 * @param array<int,WP_Post>  $posts      Posts.
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	private function render_grouped_items( array $posts, array $attributes ): string {
		$term_groups = array();
		$ungrouped   = array();

		foreach ( $posts as $post ) {
			$terms = get_the_terms( $post, Service_Menu_Post_Type::TAXONOMY_GROUP );

			if ( empty( $terms ) || is_wp_error( $terms ) ) {
				$ungrouped[] = $post;
				continue;
			}

			$term = $this->pick_primary_term_by_order( $terms );
			if ( ! isset( $term_groups[ $term->term_id ] ) ) {
				$term_groups[ $term->term_id ] = array(
					'term'  => $term,
					'posts' => array(),
				);
			}

			$term_groups[ $term->term_id ]['posts'][] = $post;
		}

		// 手動の並び順（menu_order）のときだけ、グループ内を menu_order → タイトルで並べ直す。
		// それ以外（公開日・タイトル等）は、クエリで取得した順序をグループ内でもそのまま保つ（issue #654）。
		$is_manual_order = 'menu_order' === $this->normalize_order_by( (string) ( $attributes['orderBy'] ?? 'menu_order' ) );

		$sort_posts = static function ( array $group_posts ) use ( $is_manual_order ): array {
			if ( ! $is_manual_order ) {
				return $group_posts;
			}

			usort(
				$group_posts,
				static function ( WP_Post $a, WP_Post $b ): int {
					$order = (int) $a->menu_order <=> (int) $b->menu_order;
					if ( 0 !== $order ) {
						return $order;
					}

					return strcmp( (string) $a->post_title, (string) $b->post_title );
				}
			);
			return $group_posts;
		};

		$sections = array();

		if ( ! empty( $term_groups ) ) {
			$terms = array_map(
				static function ( array $group ): object {
					return $group['term'];
				},
				$term_groups
			);

			usort(
				$terms,
				function ( $a, $b ): int {
					$order_a = $this->get_term_order_value( (int) $a->term_id );
					$order_b = $this->get_term_order_value( (int) $b->term_id );

					if ( $order_a !== $order_b ) {
						return $order_a <=> $order_b;
					}

					return strcmp( (string) $a->name, (string) $b->name );
				}
			);

			foreach ( $terms as $term ) {
				$group_posts = $sort_posts( $term_groups[ $term->term_id ]['posts'] );
				$group_mode  = $this->resolve_group_display_mode( $attributes, (int) $term->term_id );
				$sections[]  = $this->render_group_section( $term->name, $group_posts, $attributes, (int) $term->term_id, $group_mode );
			}
		}

		if ( ! empty( $ungrouped ) ) {
			$ungrouped = $sort_posts( $ungrouped );

			if ( empty( $sections ) ) {
				$group_mode = $this->resolve_group_display_mode( $attributes, null );
				$sections[] = $this->render_group_section( '', $ungrouped, $attributes, null, $group_mode );
			} else {
				$group_mode = $this->resolve_group_display_mode( $attributes, null );
				$sections[] = $this->render_group_section( __( 'Others', 'vk-booking-manager' ), $ungrouped, $attributes, null, $group_mode );
			}
		}

		return implode( '', $sections );
	}

	/**
	 * Pick primary term based on stored order (fallback: name).
	 *
	 * @param array<int,mixed> $terms Term list.
	 * @return object
	 */
	private function pick_primary_term_by_order( array $terms ): object {
		usort(
			$terms,
			function ( $a, $b ): int {
				$order_a = $this->get_term_order_value( (int) $a->term_id );
				$order_b = $this->get_term_order_value( (int) $b->term_id );

				if ( $order_a !== $order_b ) {
					return $order_a <=> $order_b;
				}

				return strcmp( (string) $a->name, (string) $b->name );
			}
		);

		return $terms[0];
	}

	/**
	 * Get term order value (smaller comes first).
	 *
	 * @param int $term_id Term ID.
	 * @return int
	 */
	private function get_term_order_value( int $term_id ): int {
		$value = (string) get_term_meta( $term_id, self::TERM_ORDER_META_KEY, true );
		$value = trim( $value );

		if ( '' === $value || ! is_numeric( $value ) ) {
			return PHP_INT_MAX;
		}

		return (int) $value;
	}

	/**
	 * Render a single group section.
	 *
	 * @param string              $title      Group title.
	 * @param array<int,WP_Post>  $posts      Group posts.
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param int|null            $term_id    Term ID.
	 * @param string              $group_mode Group display mode.
	 * @return string
	 */
	private function render_group_section( string $title, array $posts, array $attributes, ?int $term_id, string $group_mode ): string {
		$title = trim( $title );

		$title_markup = '';
		if ( '' !== $title && empty( $attributes['hideGroupTitle'] ) ) {
			$title_markup = sprintf(
				'<h3 class="vkbm-menu-loop__group-title">%s</h3>',
				esc_html( $title )
			);
		}

		$group_attributes                = $attributes;
		$group_attributes['displayMode'] = $group_mode;

		$items_markup = implode(
			'',
			array_map(
				function ( WP_Post $post ) use ( $group_attributes ): string {
					return $this->render_item( $post, $group_attributes );
				},
				$posts
			)
		);

		$term_attr        = null !== $term_id ? sprintf( ' data-term-id="%s"', esc_attr( (string) $term_id ) ) : '';
		$group_mode_class = sprintf( ' vkbm-menu-loop__group--mode-%s', esc_attr( $group_mode ) );

		return sprintf(
			'<section class="vkbm-menu-loop__group%4$s"%1$s>%2$s<div class="vkbm-menu-loop__list vkbm-menu-loop__list--%5$s">%3$s</div></section>',
			$term_attr,
			$title_markup,
			$items_markup,
			$group_mode_class,
			esc_attr( $group_mode )
		);
	}

	/**
	 * Resolve display mode for a group when the loop shows all groups.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param int|null            $term_id    Term ID.
	 * @return string
	 */
	private function resolve_group_display_mode( array $attributes, ?int $term_id ): string {
		$global_mode       = $this->normalize_display_mode( (string) ( $attributes['displayMode'] ?? 'card' ) );
		$group_filter_mode = (string) ( $attributes['groupFilterMode'] ?? 'all' );

		if ( null === $term_id || 'all' !== $group_filter_mode ) {
			return $global_mode;
		}

		$value = (string) get_term_meta( $term_id, self::TERM_GROUP_DISPLAY_MODE_META_KEY, true );
		$value = strtolower( trim( $value ) );

		if ( '' === $value || 'inherit' === $value ) {
			return $global_mode;
		}

		return $this->normalize_display_mode( $value );
	}

	/**
	 * Build query args for the loop.
	 *
	 * @param array<string,mixed> $attributes Attributes.
	 * @param string              $loop_id    Loop identifier.
	 * @return array<string,mixed>
	 */
	private function build_query_args( array $attributes, string $loop_id ): array {
		$order    = $this->normalize_order( (string) ( $attributes['order'] ?? 'ASC' ) );
		$order_by = $this->normalize_order_by( (string) ( $attributes['orderBy'] ?? 'menu_order' ) );
		$filters  = $this->get_filters_from_request( $loop_id );

		$meta_query = $this->build_menu_loop_meta_query();

		if ( $filters['staff'] > 0 ) {
			// 個別選択（_vkbm_staff_ids のシリアライズ値の部分一致）に加え、#485 で追加した
			// 「すべてのリソースが担当できる」（_vkbm_staff_all が真）のメニューも該当させる。
			// 対応リソース未設定（空）のメニューは該当しない（is_menu_visible_for_staff_filter() と同じ。#1144）。
			$staff_meta_query = array(
				'relation' => 'OR',
				array(
					'key'     => '_vkbm_staff_ids',
					'value'   => sprintf( 'i:%d;', $filters['staff'] ),
					'compare' => 'LIKE',
				),
			);
			// 無料版ではメニュー側の担当設定を使わない（Service_Menu_Post_Type::is_all_staff_assigned() も常に false）ため、
			// 「すべて」の条件は Pro 版のときだけ加える。
			if ( Staff_Editor::is_enabled() ) {
				$staff_meta_query[] = array(
					'key'     => Service_Menu_Post_Type::META_STAFF_ALL,
					'value'   => '1',
					'compare' => '=',
				);
			}
			$meta_query[] = $staff_meta_query;
		}

		$args = array(
			'post_type'             => Service_Menu_Post_Type::POST_TYPE,
			'post_status'           => $this->get_menu_post_statuses(),
			'posts_per_page'        => -1,
			'orderby'               => 'menu_order' === $order_by
				? array(
					'menu_order' => $order,
					'title'      => 'ASC',
				)
				: $order_by,
			'order'                 => $order,
			'ignore_sticky_posts'   => true,
			'meta_query'            => $meta_query,
			// 「公開日」などブロックで指定した並び順を、Post_Order_Manager に手動並び順へ書き換えさせない。
			'vkbm_force_menu_order' => false,
		);

		// 担当できるリソースがいないメニューは予約できないため、一覧に出さない（#1144）。
		$args = Service_Menu_Post_Type::exclude_unassigned_menus_from_query_args( $args );

		$tax_query = array();

		if ( '' !== $filters['keyword'] ) {
			$args['s'] = $filters['keyword'];
		}

		if ( $filters['category'] > 0 ) {
			$tax_query[] = array(
				'taxonomy' => Service_Menu_Post_Type::TAXONOMY,
				'field'    => 'term_id',
				'terms'    => $filters['category'],
			);
		}

		$group_mode = (string) ( $attributes['groupFilterMode'] ?? 'all' );
		$group_ids  = $attributes['selectedGroupIds'] ?? array();
		if ( 'selected' === $group_mode && is_array( $group_ids ) ) {
			$group_ids = array_values(
				array_filter(
					array_map( 'intval', $group_ids ),
					static function ( int $group_id ): bool {
						return $group_id > 0;
					}
				)
			);

			if ( ! empty( $group_ids ) ) {
				$tax_query[] = array(
					'taxonomy' => Service_Menu_Post_Type::TAXONOMY_GROUP,
					'field'    => 'term_id',
					'terms'    => $group_ids,
				);
			}
		}

		if ( ! empty( $tax_query ) ) {
			$args['tax_query'] = count( $tax_query ) > 1
				? array_merge( array( 'relation' => 'AND' ), $tax_query )
				: $tax_query;
		}

		return $args;
	}

	/**
	 * 公開メニューループだけに、終了後も残す設定を適用する。
	 *
	 * 予約ページの選択一覧と REST は従来の終了日条件を使い続ける。
	 *
	 * @return array<string|int, mixed> 一覧専用のメタ条件。
	 */
	private function build_menu_loop_meta_query(): array {
		$meta_query    = Service_Menu_Post_Type::build_public_listing_meta_query();
		$meta_query[1] = array(
			'relation' => 'OR',
			Service_Period::build_not_ended_meta_query( Service_Period::get_today() ),
			array(
				'key'     => '_vkbm_keep_ended_in_list',
				'value'   => '1',
				'compare' => '=',
			),
		);
		return $meta_query;
	}

	/**
	 * Normalize display mode.
	 *
	 * @param string $mode Raw mode.
	 * @return string
	 */
	private function normalize_display_mode( string $mode ): string {
		$mode = strtolower( trim( $mode ) );

		if ( in_array( $mode, array( 'card', 'text' ), true ) ) {
			return $mode;
		}

		return 'card';
	}

	/**
	 * Build wrapper style attribute.
	 *
	 * @param array<string,mixed> $attributes Attributes.
	 * @return string
	 */
	private function build_wrapper_style( array $attributes ): string {
		$styles = array(
			'--vkbm-menu-loop-gap:1.5rem',
		);

		return $styles ? ' style="' . esc_attr( implode( ';', $styles ) ) . '"' : '';
	}

	/**
	 * サービスメニューのカードを描画する。
	 *
	 * @param WP_Post             $post       サービスメニュー投稿。
	 * @param array<string,mixed> $attributes ブロック属性。
	 * @return string カードの HTML。
	 */
	private function render_item( WP_Post $post, array $attributes ): string {
		$mode = $this->normalize_display_mode( (string) ( $attributes['displayMode'] ?? 'card' ) );
		if ( 'text' === $mode ) {
			return $this->render_text_item( $post, $attributes );
		}

		$parts = array();

		if ( ! empty( $attributes['showImage'] ) && VKBM_Helper::has_thumbnail( $post, 'direct' ) ) {
			// 選択可能な比率だけを画像枠のクラスに反映する。
			$media_class = 'vkbm-menu-loop__card-media';
			$image_ratio = $attributes['imageAspectRatio'] ?? 'content';
			if ( in_array( $image_ratio, array( 'original', '1-1', '4-3', '16-9' ), true ) ) {
				$media_class .= ' vkbm-menu-loop__card-media--ratio-' . $image_ratio;
			}

			$parts[] = sprintf(
				'<div class="%1$s">%2$s</div>',
				esc_attr( $media_class ),
				$this->get_card_image_html( $post )
			);
		}

		$body_markup = $this->render_card_body( $post, $attributes );

		$parts[] = sprintf( '<div class="vkbm-menu-loop__card-body">%s</div>', $body_markup );

		$ended_class = '1' === (string) get_post_meta( $post->ID, '_vkbm_keep_ended_in_list', true )
			&& Service_Period::is_ended( Service_Period::get_period( $post->ID )['end'], Service_Period::get_today() ) ? ' is-ended' : '';

		return sprintf(
			'<article class="vkbm-menu-loop__item vkbm-menu-loop__card-item%3$s%4$s" data-menu-id="%1$d">%2$s</article>',
			(int) $post->ID,
			implode( '', $parts ),
			Settings_Sanitizer::has_menu_card_surface( $this->get_provider_settings() )
				? ' vkbm-menu-loop__card-item--has-surface'
				: '',
			$ended_class
		);
	}

	/**
	 * 詳細ページへのリンクに足すクエリ（絞り込み検索で選んだ日付）を返す。
	 *
	 * @param array<string,mixed> $attributes 描画の属性。
	 * @return array<string,string> 足すクエリ。日付を引き継がないときは空配列。
	 */
	private function get_detail_link_query( array $attributes ): array {
		$query = $attributes['detailLinkQuery'] ?? array();
		if ( ! is_array( $query ) ) {
			return array();
		}

		// 引き継ぐのは検証済みの日付2つだけ（それ以外のキーは付けない）。
		return Menu_Date_Filter::normalize_carry_dates(
			is_string( $query['date'] ?? null ) ? $query['date'] : '',
			is_string( $query['check_out_date'] ?? null ) ? $query['check_out_date'] : ''
		);
	}

	/**
	 * カード表示のアイキャッチ画像の img タグを生成する。
	 *
	 * 画像枠を埋められる解像度の画像が選ばれるよう、sizes 属性を指定したうえで、コアが付ける sizes="auto" を取り除く。
	 *
	 * @param WP_Post $post サービスメニューの投稿。
	 * @return string img タグの HTML。アイキャッチ画像が無い場合は空文字。
	 */
	private function get_card_image_html( WP_Post $post ): string {
		// 既定のクラスを残しつつ、カード画像を見分けるクラスと sizes 属性を指定する。
		$image = VKBM_Helper::get_thumbnail_html(
			$post,
			'large',
			'direct',
			array(
				'class' => 'attachment-large size-large ' . self::CARD_IMAGE_CLASS,
				'sizes' => self::CARD_IMAGE_SIZES,
			)
		);

		// wp_get_attachment_image() が遅延読み込みの画像に付けた sizes="auto" を取り除く。
		return VKBM_Helper::remove_img_auto_sizes( $image );
	}

	/**
	 * Render a minimal text row item.
	 *
	 * @param WP_Post             $post       Post object.
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	private function render_text_item( WP_Post $post, array $attributes ): string {
		$segments = array();

		$title_text = esc_html( Service_Menu_Texts::get_title( $post ) );
		$edit_link  = $this->get_menu_edit_link_markup( $post );

		$use_detail_page = '1' === (string) get_post_meta( $post->ID, self::META_USE_DETAIL_PAGE, true );
		if ( $use_detail_page ) {
			$title_markup = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $this->detail_link->get_detail_url( $post, $this->get_detail_link_query( $attributes ) ) ), $title_text );
		} else {
			$title_markup = $title_text;
		}

		if ( '' !== $edit_link ) {
			$title_markup .= ' ' . $edit_link;
		}

		if ( \VKBookingManager\Tickets\Ticket_Types::required_types( (int) $post->ID ) ) {
			$title_markup .= ' <span class="vkbm-menu-loop__ticket">' . esc_html__( 'Ticket required', 'vk-booking-manager' ) . '</span>';
		}
		$segments[] = sprintf( '<div class="vkbm-menu-loop__text-title">%s</div>', wp_kses_post( $title_markup ) );

		$price_markup = '';
		$price        = get_post_meta( $post->ID, '_vkbm_base_price', true );
		$price_hidden = Service_Menu_Post_Type::is_price_hidden( $post->ID );
		$lodging_rows = Lodging_Price_Display::get_menu_price_rows( $post->ID );
		if ( $price_hidden ) {
			$price_markup = '';
		} elseif ( array() !== $lodging_rows ) {
			// 日によって料金が変わる泊のプランは、最安＋「〜」で表記する（料金区分があれば区分ごとに並べる）。
			$price_markup = sprintf(
				'<div class="vkbm-menu-loop__text-price">%s</div>',
				wp_kses_post( $this->render_lodging_price_rows( $post->ID, $lodging_rows ) )
			);
		} elseif ( is_numeric( $price ) && (int) $price >= 0 ) {
			// 1ツアーあたりのメニューだけ「¥30,000 / 1ツアー」と単位を付ける（1名あたりは金額だけの表示のまま）。
			$price_text   = Service_Menu_Post_Type::is_price_per_booking( $post->ID )
				? $this->append_tax_label(
					Public_Price_Display::format_price_with_unit_html(
						(int) $price,
						false,
						Booking_Price_Display::get_unit_label()
					)
				)
				: $this->format_price_display( (int) $price );
			$price_markup = sprintf(
				'<div class="vkbm-menu-loop__text-price">%s</div>',
				wp_kses_post( $price_text )
			);
		}

		$actions = $this->render_actions(
			$post,
			array_merge(
				$attributes,
				array(
					'showDetailButton' => false,
				)
			)
		);
		if ( '' !== $actions ) {
			$actions_markup = $actions;
		} else {
			$actions_markup = '';
		}

		$trailing_markup = implode( '', array_filter( array( $price_markup, $actions_markup ) ) );
		if ( '' !== $trailing_markup ) {
			$segments[] = sprintf( '<div class="vkbm-menu-loop__text-trailing">%s</div>', $trailing_markup );
		}

		return sprintf(
			'<div class="vkbm-menu-loop__item vkbm-menu-loop__text-item" data-menu-id="%1$d"><div class="vkbm-menu-loop__text-row">%2$s</div></div>',
			(int) $post->ID,
			implode( '', $segments )
		);
	}

	/**
	 * Render a standalone menu card for the specified menu.
	 *
	 * @param int                 $menu_id    Menu post ID.
	 * @param array<string,mixed> $overrides  Attribute overrides.
	 * @return string
	 */
	public function render_menu_card( int $menu_id, array $overrides = array() ): string {
		$post = get_post( $menu_id );

		if ( ! $post instanceof WP_Post || Service_Menu_Post_Type::POST_TYPE !== $post->post_type ) {
			return '';
		}

		if ( 'private' === $post->post_status && ! current_user_can( Capabilities::VIEW_SERVICE_MENUS ) ) {
			return '';
		}

		// 公開ステータスのホワイトリスト。draft / pending / future / trash / auto-draft などを描画しない。
		// selectedMenuId 等で非公開ステータスのサービスを手動指定された場合に、
		// 下書きやゴミ箱の内容が公開フロントへ描画されるのを防ぐ。
		// （private は直前の権限チェックを通過したもののみ残る。）
		if ( ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			return '';
		}

		$attributes = array_merge(
			$this->get_default_attributes(),
			$overrides
		);

		return $this->render_item( $post, $attributes );
	}

	/**
	 * 予約ページのサービスメニュー一覧（メニュー選択用）の HTML を返す。
	 *
	 * @param int        $staff_id 絞り込み検索で選択されているスタッフの投稿ID（#429）。
	 *                             0（指名なし）のときは絞り込みを行わず全メニューを表示する。
	 * @param array<int> $tag_ids  絞り込み検索で選択されているリソースタグのターム ID配列（#431・AND条件）。
	 *                             空配列のときは絞り込みを行わず全メニューを表示する。
	 * @param string     $date     絞り込み検索で選択されている日付（Y-m-d）。空文字のときは日付で絞り込まない。
	 *                             宿泊のサイトではチェックイン日。
	 * @param string     $check_out_date 絞り込み検索で選択されているチェックアウト日（Y-m-d。宿泊のサイトだけ使う）。
	 * @return string 一覧の HTML。表示するメニューが無いときは空文字。
	 */
	public function render_menu_selection_list( int $staff_id = 0, array $tag_ids = array(), string $date = '', string $check_out_date = '' ): string {
		return $this->get_selection_list( $staff_id, $tag_ids, $date, true, $check_out_date )['html'];
	}

	/**
	 * 予約ページのサービスメニュー一覧の HTML と、予約可能なメニューの投稿IDを返す。
	 *
	 * 「メニュー」プルダウンの選択肢を一覧と同じ絞り込み結果にそろえるため、
	 * HTML と ID に同じ絞り込み（スタッフ・リソースタグ・日付）を適用する。
	 *
	 * @param int        $staff_id  絞り込み検索で選択されているスタッフの投稿ID。0 は絞り込みなし。
	 * @param array<int> $tag_ids   絞り込み検索で選択されているリソースタグのターム ID配列。
	 * @param string     $date      絞り込み検索で選択されている日付（Y-m-d）。空文字は絞り込みなし。宿泊のサイトではチェックイン日。
	 * @param bool       $with_html false のときは HTML を作らず空文字にする（ID だけが必要なとき）。
	 * @param string     $check_out_date 絞り込み検索で選択されているチェックアウト日（Y-m-d。宿泊のサイトだけ使う）。
	 * @return array{html: string, menu_ids: array<int>} 一覧の HTML（表示するメニューが無いときは空文字）と予約可能なメニューの投稿ID。
	 */
	public function get_selection_list( int $staff_id = 0, array $tag_ids = array(), string $date = '', bool $with_html = true, string $check_out_date = '' ): array {
		$posts    = $this->get_selection_list_posts( $staff_id, $tag_ids, $date, $check_out_date );
		$menu_ids = array_map(
			static function ( WP_Post $post ): int {
				return (int) $post->ID;
			},
			array_values(
				array_filter(
					$posts,
					static function ( WP_Post $post ): bool {
						return ! Service_Period::is_ended( Service_Period::get_period( $post->ID )['end'], Service_Period::get_today() );
					}
				)
			)
		);

		if ( empty( $posts ) || ! $with_html ) {
			return array(
				'html'     => '',
				'menu_ids' => $menu_ids,
			);
		}

		$this->prime_gallery_attachment_caches( $posts );
		$this->prime_assigned_staff_post_caches( $posts );

		$attributes = array_merge(
			$this->get_default_attributes(),
			array(
				'showDetailButton'  => true,
				'showReserveButton' => true,
				'disableTitleLink'  => true,
				// 詳細ページへのリンクに、絞り込み検索で選んだ日付を付けて引き継ぐ。
				'detailLinkQuery'   => Menu_Date_Filter::normalize_carry_dates( $date, $check_out_date ),
			)
		);

		$provider_settings              = $this->get_provider_settings();
		$mode                           = $this->normalize_display_mode(
			(string) ( $provider_settings['reservation_menu_list_display_mode'] ?? 'card' )
		);
		$attributes['displayMode']      = $mode;
		$attributes['imageAspectRatio'] = $this->get_reservation_card_image_aspect_ratio();

		$items_markup = $this->render_grouped_items( $posts, $attributes );

		return array(
			'html'     => sprintf(
				'<div class="vkbm-menu-loop vkbm-menu-loop--selection vkbm-menu-loop--mode-%2$s"><div class="vkbm-menu-loop__list vkbm-menu-loop__list--%2$s">%1$s</div></div>',
				$items_markup,
				esc_attr( $mode )
			),
			'menu_ids' => $menu_ids,
		);
	}

	/**
	 * 予約ブロック内のカードに使う画像比率を取得する。
	 *
	 * @return string 許可された画像比率。未設定・不正値は content。
	 */
	public function get_reservation_card_image_aspect_ratio(): string {
		return Settings_Sanitizer::resolve_reservation_menu_list_image_aspect_ratio( $this->get_provider_settings() );
	}

	/**
	 * 予約ページのサービスメニュー一覧に表示するメニュー投稿を、絞り込み後の状態で返す。
	 *
	 * @param int        $staff_id 絞り込み検索で選択されているスタッフの投稿ID（#429）。
	 * @param array<int> $tag_ids  絞り込み検索で選択されているリソースタグのターム ID配列（#431・AND条件）。
	 * @param string     $date     絞り込み検索で選択されている日付（Y-m-d）。空文字は日付で絞り込まない。宿泊のサイトではチェックイン日。
	 * @param string     $check_out_date 絞り込み検索で選択されているチェックアウト日（Y-m-d。宿泊のサイトだけ使う）。
	 * @return array<int, WP_Post> 表示するメニュー投稿。
	 */
	private function get_selection_list_posts( int $staff_id, array $tag_ids, string $date, string $check_out_date = '' ): array {
		// #431: タグを「すべて」持つリソースの投稿ID集合を先に1回だけ求め、ループ内で使い回す。
		// タグ未指定（$tag_ids が空）のときは null にし、絞り込みを行わない扱いにする
		// （空配列だと「該当リソース0件」と区別できないため）。
		$resource_ids_for_tags = empty( $tag_ids ) ? null : Resource_Tag_Taxonomy::get_resource_ids_for_tags( $tag_ids );

		$query = new WP_Query(
			// 担当できるリソースがいないメニューは予約できないため、一覧に出さない（#1144）。
			Service_Menu_Post_Type::exclude_unassigned_menus_from_query_args(
				array(
					'post_type'           => Service_Menu_Post_Type::POST_TYPE,
					'post_status'         => $this->get_menu_post_statuses(),
					'posts_per_page'      => -1,
					'orderby'             => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
					'order'               => 'ASC',
					'ignore_sticky_posts' => true,
					'meta_query'          => Service_Menu_Post_Type::build_public_listing_meta_query(),
				)
			)
		);

		$posts = array();
		while ( $query->have_posts() ) {
			$query->the_post();
			$post = get_post();
			// #429: スタッフ絞り込みは meta の LIKE 一致（シリアライズ値の部分一致）に頼らず、
			// 取得済みの投稿ごとに配列化した対応スタッフIDで判定する。
			// #431: リソースタグ絞り込みも同様に、投稿ごとの対応スタッフIDと
			// タグを持つリソースID集合の積で判定する（AND条件）。
			if (
				$post instanceof WP_Post
				&& $this->is_menu_visible_for_staff_filter( $post, $staff_id )
				&& $this->is_menu_visible_for_tag_filter( $post, $resource_ids_for_tags )
			) {
				$posts[] = $post;
			}
		}
		wp_reset_postdata();

		// 日付指定時は予約可能日だけを扱うため、終了済みの追加取得は行わない。
		if ( '' === $date && ! empty( $this->get_provider_settings()['reservation_show_ended_menus'] ) ) {
			$ended_meta_query    = Service_Menu_Post_Type::build_public_listing_meta_query();
			$ended_meta_query[1] = array(
				'key'     => Service_Period::META_END,
				'value'   => Service_Period::get_today(),
				'compare' => '<',
				'type'    => 'DATE',
			);
			$ended_meta_query[]  = array(
				'key'     => '_vkbm_keep_ended_in_list',
				'value'   => '1',
				'compare' => '=',
			);
			$ended_query         = new WP_Query(
				Service_Menu_Post_Type::exclude_unassigned_menus_from_query_args(
					array(
						'post_type'           => Service_Menu_Post_Type::POST_TYPE,
						'post_status'         => $this->get_menu_post_statuses(),
						'posts_per_page'      => -1,
						'orderby'             => array(
							'menu_order' => 'ASC',
							'title'      => 'ASC',
						),
						'order'               => 'ASC',
						'ignore_sticky_posts' => true,
						'meta_query'          => $ended_meta_query,
					)
				)
			);
			while ( $ended_query->have_posts() ) {
				$ended_query->the_post();
				$post = get_post();
				if ( $post instanceof WP_Post
					&& $this->is_menu_visible_for_staff_filter( $post, $staff_id )
					&& $this->is_menu_visible_for_tag_filter( $post, $resource_ids_for_tags ) ) {
					$posts[] = $post;
				}
			}
			wp_reset_postdata();
			// 取得した ID だけを、元の一覧と同じ WordPress の並び順で並べ直す。
			if ( count( $posts ) > 1 ) {
				$posts = get_posts(
					array(
						'post_type'        => Service_Menu_Post_Type::POST_TYPE,
						'post_status'      => $this->get_menu_post_statuses(),
						'post__in'         => wp_list_pluck( $posts, 'ID' ),
						'posts_per_page'   => -1,
						'orderby'          => array(
							'menu_order' => 'ASC',
							'title'      => 'ASC',
						),
						'suppress_filters' => false,
					)
				);
			}
		}

		// 日付で絞り込む。スタッフ・タグの条件を通ったメニューだけを、日付の判定にかける。
		if ( '' !== $date && ! empty( $posts ) ) {
			$bookable_ids = $this->get_menu_date_filter()->filter_menu_ids(
				array_map(
					static function ( WP_Post $post ): int {
						return (int) $post->ID;
					},
					$posts
				),
				$date,
				$staff_id,
				$tag_ids,
				$check_out_date
			);

			$posts = array_values(
				array_filter(
					$posts,
					static function ( WP_Post $post ) use ( $bookable_ids ): bool {
						return in_array( (int) $post->ID, $bookable_ids, true );
					}
				)
			);
		}

		return $posts;
	}

	/**
	 * 日付で予約できるメニューを判定するヘルパーを返す（初回に生成して使い回す）。
	 *
	 * @return Menu_Date_Filter 日付による絞り込みの判定。
	 */
	private function get_menu_date_filter(): Menu_Date_Filter {
		if ( null === $this->menu_date_filter ) {
			$this->menu_date_filter = new Menu_Date_Filter();
		}

		return $this->menu_date_filter;
	}

	/**
	 * 絞り込み検索でスタッフが選択されているとき、そのメニューを一覧に表示してよいかを判定する（#429）。
	 *
	 * サーバ側（本メソッド）とフロント（app.js の extractAssignableStaffIds を使った判定）とで
	 * 判定基準を一致させている。基準は以下のとおり。
	 * - $staff_id が0（指名なし）のとき、またはスタッフ機能（指名機能）自体がサイト全体で無効
	 *   （無料版、または基本設定でOFF）のときは、絞り込みを行わず常に表示する（staff パラメータを無視する）。
	 * - メニュー単位で指名を使わない設定（Staff_Editor::is_nomination_enabled_for_menu() が false）の
	 *   メニューは、スタッフ選択中は一覧から外す（そのメニューはそもそも指名という概念を持たないため）。
	 * - メニューの対応スタッフ（_vkbm_staff_ids）が未登録（空）のメニューは表示しない
	 *   （Availability_Service::resolve_staff_ids() が対応スタッフ未設定のメニューを
	 *   指名の有無に関わらず受け付けない仕様と一致させるため。#1144）。
	 * - 対応スタッフが設定されている場合は、その中に $staff_id が含まれるときだけ表示する。
	 *
	 * @param WP_Post $post      サービスメニュー投稿。
	 * @param int     $staff_id  絞り込み対象スタッフの投稿ID。0は絞り込みなし（指名なし）を表す。
	 * @return bool 一覧に表示してよい場合は true。
	 */
	private function is_menu_visible_for_staff_filter( WP_Post $post, int $staff_id ): bool {
		if ( $staff_id <= 0 ) {
			return true;
		}

		// スタッフ機能（指名機能）自体がサイト全体で無効な場合は staff パラメータを無視し、
		// 絞り込みを行わない（無料版・基本設定でOFFのときの安全側フォールバック）。
		if ( ! Staff_Editor::is_nomination_enabled() ) {
			return true;
		}

		// メニュー単位で指名を使わない設定のメニューは、スタッフ選択中は一覧から外す。
		if ( ! Staff_Editor::is_nomination_enabled_for_menu( $post->ID ) ) {
			return false;
		}

		// #485: 「すべてのリソースが担当できる」は公開中の全リソースへ展開済み（Service_Menu_Post_Type::get_assignable_staff_ids()）。
		// 対応スタッフが未登録のメニューは、どのスタッフを選んでも該当しない（#1144）。
		return in_array( $staff_id, Service_Menu_Post_Type::get_assignable_staff_ids( $post->ID ), true );
	}

	/**
	 * 絞り込み検索でリソースタグが選択されているとき、そのメニューを一覧に表示してよいかを判定する（#431）。
	 *
	 * $staff_id と異なり、タグ検索は指名機能（staff_enabled）の ON/OFF に関係なく機能させる
	 * 仕様（issue #431 完了条件）のため、is_menu_visible_for_staff_filter() と違って
	 * Staff_Editor::is_nomination_enabled() 等のチェックは行わない。
	 *
	 * 判定基準（以下の順で評価する。上の条件に当てはまった時点で以降は評価しない）:
	 * 1. $resource_ids_for_tags が null（タグ未選択）のときは絞り込みを行わず常に表示する。
	 * 2. $resource_ids_for_tags が空配列（選択したタグを「すべて」持つリソースが1件も無い）の
	 *    ときは、対応スタッフ未登録のメニューを含め、どのメニューも表示しない
	 *    （issue #431 完了条件「該当するリソースが0件になった場合はメニュー一覧を空にする」）。
	 * 3. 対応スタッフの中にタグを持つリソースが1人でも含まれるときだけ表示する。対応スタッフ
	 *    （_vkbm_staff_ids）が未登録（空）のメニューは表示しない
	 *    （is_menu_visible_for_staff_filter() と判定基準を揃える。#1144）。
	 *
	 * @param WP_Post         $post                  サービスメニュー投稿。
	 * @param array<int>|null $resource_ids_for_tags  選択中のタグを「すべて」持つリソースの投稿ID配列。
	 *                                                 null は絞り込みなし（タグ未選択）を表す。
	 * @return bool 一覧に表示してよい場合は true。
	 */
	private function is_menu_visible_for_tag_filter( WP_Post $post, ?array $resource_ids_for_tags ): bool {
		if ( null === $resource_ids_for_tags ) {
			return true;
		}

		if ( empty( $resource_ids_for_tags ) ) {
			return false;
		}

		// #485: 「すべてのリソースが担当できる」は公開中の全リソースへ展開済み（Service_Menu_Post_Type::get_assignable_staff_ids()）。
		$staff_ids = Service_Menu_Post_Type::get_assignable_staff_ids( $post->ID );

		return ! empty( array_intersect( $staff_ids, $resource_ids_for_tags ) );
	}

	/**
	 * Determine which post statuses are visible in menu lists.
	 *
	 * @return array<int, string>
	 */
	private function get_menu_post_statuses(): array {
		if ( current_user_can( Capabilities::VIEW_SERVICE_MENUS ) ) {
			return array( 'publish', 'private' );
		}

		return array( 'publish' );
	}

	/**
	 * カードに表示する説明文（抜粋）を取得する。
	 *
	 * 抜粋を取る間だけ、対象のメニューを「いま表示中の投稿」（グローバル $post と関連する投稿データ）にし、
	 * 取得後は呼び出し前の状態へ戻す。
	 * テーマや他プラグインの抜粋フィルターがグローバル $post を参照すると、
	 * 抜粋が空のメニューで全カードがページ側の投稿の文になるため（#1110）。
	 *
	 * @param WP_Post $post サービスメニューの投稿。
	 * @return string 抜粋（出力用の安全化はしていない）。
	 */
	private function get_card_excerpt( WP_Post $post ): string {
		// setup_postdata() が書き換えるグローバル変数を退避する。
		$global_names = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );
		$saved        = array();
		foreach ( $global_names as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$saved[ $name ] = $GLOBALS[ $name ];
			}
		}

		// 抜粋を表示中の言語の値に置き換えた投稿で取る（言語の値が無ければ渡した投稿のまま）。
		$post = Service_Menu_Texts::localize_post( $post );

		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 抜粋フィルターが参照する表示中の投稿を一時的に差し替え、finally で戻す。
			$GLOBALS['post'] = $post;
			setup_postdata( $post );

			return (string) get_the_excerpt( $post );
		} finally {
			// 退避したグローバル変数を戻し、元々無かったものは消す。
			foreach ( $global_names as $name ) {
				if ( array_key_exists( $name, $saved ) ) {
					$GLOBALS[ $name ] = $saved[ $name ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- コアのグローバル変数を退避した値へ戻す。
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	/**
	 * Build card body markup.
	 *
	 * @param WP_Post             $post       Post object.
	 * @param array<string,mixed> $attributes Attributes.
	 * @return string
	 */
	private function render_card_body( WP_Post $post, array $attributes ): string {
		$segments  = array();
		$edit_link = $this->get_menu_edit_link_markup( $post );

		if ( ! empty( $attributes['showCategories'] ) ) {
			$segments[] = $this->render_categories( $post );
		}

		$use_detail_page = '1' === (string) get_post_meta( $post->ID, self::META_USE_DETAIL_PAGE, true );
		if ( ! empty( $attributes['disableTitleLink'] ) || ! $use_detail_page ) {
			$title_markup = esc_html( Service_Menu_Texts::get_title( $post ) );
		} else {
			$title_markup = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $this->detail_link->get_detail_url( $post, $this->get_detail_link_query( $attributes ) ) ),
				esc_html( Service_Menu_Texts::get_title( $post ) )
			);
		}

		if ( '' !== $edit_link ) {
			$title_markup .= ' ' . $edit_link;
		}

		if ( \VKBookingManager\Tickets\Ticket_Types::required_types( (int) $post->ID ) ) {
			$title_markup .= ' <span class="vkbm-menu-loop__ticket">' . esc_html__( 'Ticket required', 'vk-booking-manager' ) . '</span>';
		}
		$segments[] = sprintf(
			'<h3 class="vkbm-menu-loop__card-title">%s</h3>',
			wp_kses_post( $title_markup )
		);

		$catch_copy = get_post_meta( $post->ID, '_vkbm_catch_copy', true );
		if ( '' !== trim( (string) $catch_copy ) ) {
			$segments[] = sprintf(
				'<p class="vkbm-menu-loop__card-catch">%s</p>',
				esc_html( $catch_copy )
			);
		}

		if ( ! empty( $attributes['showExcerpt'] ) ) {
			$excerpt = $this->get_card_excerpt( $post );
			if ( '' !== trim( (string) $excerpt ) ) {
				$segments[] = sprintf(
					'<div class="vkbm-menu-loop__card-excerpt">%s</div>',
					wp_kses_post( wpautop( $excerpt ) )
				);
			}
		}

		// アクションボタンをメタ情報の表示有無と独立して扱うかどうか。
		// menu-card ブロックのみ true を渡す。menu-loop は未指定（既定 false）のため従来挙動を完全維持する。
		$actions_independent_of_meta = ! empty( $attributes['actionsIndependentOfMeta'] );

		if ( $actions_independent_of_meta ) {
			// menu-card 専用パス: アクションボタンは showMeta と独立して showReserveButton 等に従う。
			$actions_markup = $this->render_actions( $post, $attributes );

			if ( ! empty( $attributes['showMeta'] ) ) {
				// メタ情報表示時は、従来どおりメタ（dl・料金）とアクションを同じラッパ内にまとめる。
				$meta_markup = $this->render_meta_information( $post, $attributes, $actions_markup );
				if ( '' !== $meta_markup ) {
					$segments[] = $meta_markup;
				}
			} elseif ( '' !== $actions_markup ) {
				// メタ情報非表示時でも、アクションボタンのみを同等のラッパ構造で出力する。
				$segments[] = sprintf(
					'<div class="vkbm-menu-loop__card-meta-wrap"><div class="vkbm-menu-loop__card-meta-side">%s</div></div>',
					$actions_markup
				);
			}
		} elseif ( ! empty( $attributes['showMeta'] ) ) {
			// menu-loop 従来パス: メタ情報・料金・アクションをまとめて showMeta で出し分ける（既存挙動）。
			$meta_markup = $this->render_meta_information( $post, $attributes );
			if ( '' !== $meta_markup ) {
				$segments[] = $meta_markup;
			}
		}

		return implode( '', array_filter( $segments ) );
	}

	/**
	 * 一覧に出すメニューのサブ画像の添付をまとめて先読みする。
	 *
	 * 添付ごとの画像判定（wp_attachment_is_image）が1件ずつ問い合わせるのを防ぐため、
	 * 描画前に全メニューの添付をキャッシュへ載せる。
	 *
	 * @param array<int,WP_Post> $posts 描画するサービスメニューの投稿。
	 */
	private function prime_gallery_attachment_caches( array $posts ): void {
		$attachment_ids = array();
		foreach ( $posts as $menu_post ) {
			$stored = get_post_meta( $menu_post->ID, Service_Menu_Post_Type::META_GALLERY_IDS, true );
			if ( is_array( $stored ) ) {
				$attachment_ids = array_merge( $attachment_ids, array_map( 'absint', $stored ) );
			}
		}

		$attachment_ids = array_values( array_unique( array_filter( $attachment_ids ) ) );
		if ( ! empty( $attachment_ids ) ) {
			_prime_post_caches( $attachment_ids, false, true );
		}
	}

	/**
	 * このメニューのカードに、個別選択の担当リソース名を並べて表示するかどうかを返す。
	 *
	 * 指名が有効で、かつ「すべてのリソースが担当できる」ではないメニューが対象。
	 * カードの表示と、描画前の先読みで同じ判定を使うために1か所にまとめている。
	 *
	 * @param int $menu_id サービスメニューの投稿ID。
	 * @return bool 担当リソース名を並べるなら true。
	 */
	private function lists_assigned_staff_names( int $menu_id ): bool {
		return Staff_Editor::is_nomination_enabled_for_menu( $menu_id ) && ! Service_Menu_Post_Type::is_all_staff_assigned( $menu_id );
	}

	/**
	 * 個別選択の担当リソース名を出すカードのため、担当リソースの投稿をまとめてキャッシュへ載せる。
	 *
	 * render_meta_information() がカードごとにリソース名と翻訳メタを引いても、
	 * 問い合わせが増えないようにする。名前を出すのは lists_assigned_staff_names() が true の
	 * メニューだけなので、該当するメニューが無ければ何も読み込まない。
	 *
	 * @param array<int,WP_Post> $posts 描画するサービスメニューの投稿。
	 */
	private function prime_assigned_staff_post_caches( array $posts ): void {
		// 名前を表示するメニューが担当できるリソースIDを集める。
		$assigned_ids = array();
		foreach ( $posts as $menu_post ) {
			if ( ! $this->lists_assigned_staff_names( $menu_post->ID ) ) {
				continue;
			}
			$assigned_ids = array_merge( $assigned_ids, Service_Menu_Post_Type::get_assignable_staff_ids( $menu_post->ID ) );
		}

		if ( empty( $assigned_ids ) ) {
			return;
		}

		// 公開中のリソースだけを読み込む（カード側も公開中だけを表示するため）。
		$prime_ids = array_values( array_intersect( Service_Menu_Post_Type::get_published_resource_ids(), $assigned_ids ) );
		if ( ! empty( $prime_ids ) ) {
			_prime_post_caches( $prime_ids, false, true );
		}
	}

	/**
	 * サブ画像のスクリプトのハンドル名。
	 */
	public const GALLERY_SCRIPT_HANDLE = 'vkbm-menu-gallery-lightbox';

	/**
	 * サブ画像の拡大表示（ライトボックス）用の文言を返す。
	 *
	 * @return array<string,string> キーごとの文言。
	 */
	private static function get_gallery_lightbox_strings(): array {
		return array(
			'dialogLabel' => __( 'Photo viewer', 'vk-booking-manager' ),
			'close'       => __( 'Close', 'vk-booking-manager' ),
			'previous'    => __( 'Previous photo', 'vk-booking-manager' ),
			'next'        => __( 'Next photo', 'vk-booking-manager' ),
			/* translators: 1: current photo number, 2: total number of photos. */
			'position'    => __( '%1$d / %2$d', 'vk-booking-manager' ),
		);
	}

	/**
	 * サブ画像の拡大表示のスクリプトを読み込む。
	 *
	 * メニューカードの出力と、予約ブロックのあるページ（カードを後から差し込む）の両方から呼ぶ。
	 * 何度呼んでも登録・読み込みは1回だけ行う。
	 */
	public static function enqueue_gallery_assets(): void {
		if ( ! wp_script_is( self::GALLERY_SCRIPT_HANDLE, 'registered' ) ) {
			wp_register_script(
				self::GALLERY_SCRIPT_HANDLE,
				VKBM_PLUGIN_DIR_URL . 'assets/js/menu-gallery-lightbox.js',
				array(),
				defined( 'VKBM_VERSION' ) ? VKBM_VERSION : null,
				true
			);
			wp_localize_script(
				self::GALLERY_SCRIPT_HANDLE,
				'vkbmMenuGallery',
				array( 'i18n' => self::get_gallery_lightbox_strings() )
			);
		}

		wp_enqueue_script( self::GALLERY_SCRIPT_HANDLE );
	}

	/**
	 * メニューのサブ画像をカード用のサムネイル一覧として描画する。
	 *
	 * 登録された画像をすべて、登録順に出す。0枚のときは何も出さない。
	 * サムネイルは拡大表示用のボタンで包み、拡大に使う画像の情報は data 属性に持たせる。
	 *
	 * @param WP_Post $post サービスメニューの投稿。
	 * @return string サブ画像一覧の HTML（0枚のときは空文字）。
	 */
	private function render_gallery( WP_Post $post ): string {
		$attachment_ids = Service_Menu_Post_Type::get_gallery_attachment_ids( $post->ID );
		$total          = count( $attachment_ids );
		if ( 0 === $total ) {
			return '';
		}

		$menu_title = Service_Menu_Texts::get_title( $post );
		$items      = '';

		foreach ( $attachment_ids as $index => $attachment_id ) {
			$position = $index + 1;

			// 拡大表示用の画像（large。無ければ full）。
			$large_url = wp_get_attachment_image_url( $attachment_id, 'large' );
			if ( ! is_string( $large_url ) || '' === $large_url ) {
				continue;
			}
			$large_srcset = wp_get_attachment_image_srcset( $attachment_id, 'large' );

			// 代替テキストはメディアライブラリの値。空ならメニュー名と位置で補う。
			$alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
			if ( '' === $alt ) {
				$alt = sprintf(
					/* translators: 1: photo number, 2: total number of photos, 3: menu name. */
					__( 'Photo of %3$s %1$d/%2$d', 'vk-booking-manager' ),
					$position,
					$total,
					$menu_title
				);
			}
			$caption = trim( wp_strip_all_tags( (string) wp_get_attachment_caption( $attachment_id ) ) );

			$thumbnail = wp_get_attachment_image(
				$attachment_id,
				'thumbnail',
				false,
				array(
					'class'    => 'vkbm-menu-loop__gallery-image',
					'alt'      => '',
					'loading'  => 'lazy',
					'decoding' => 'async',
					'sizes'    => '64px',
				)
			);

			$items .= sprintf(
				'<li class="vkbm-menu-loop__gallery-item"><button type="button" class="vkbm-menu-loop__gallery-button" aria-haspopup="dialog" aria-label="%1$s" data-vkbm-gallery-src="%2$s" data-vkbm-gallery-srcset="%3$s" data-vkbm-gallery-alt="%4$s" data-vkbm-gallery-caption="%5$s">%6$s</button></li>',
				esc_attr(
					sprintf(
						/* translators: 1: photo number, 2: total number of photos. */
						__( 'Enlarge photo %1$d (%2$d in total)', 'vk-booking-manager' ),
						$position,
						$total
					)
				),
				esc_url( $large_url ),
				esc_attr( (string) $large_srcset ),
				esc_attr( $alt ),
				esc_attr( $caption ),
				$thumbnail
			);
		}

		if ( '' === $items ) {
			return '';
		}

		self::enqueue_gallery_assets();

		return sprintf(
			'<ul class="vkbm-menu-loop__gallery" data-vkbm-gallery-label="%1$s">%2$s</ul>',
			esc_attr(
				sprintf(
					/* translators: %s: menu name. */
					__( 'Photos of %s', 'vk-booking-manager' ),
					$menu_title
				)
			),
			$items
		);
	}

	/**
	 * Render meta information markup.
	 *
	 * @param WP_Post             $post           Post object.
	 * @param array<string,mixed> $attributes     Attributes.
	 * @param string|null         $actions_markup 事前生成済みのアクションボタンHTML。null の場合はこのメソッド内で生成する。
	 * @return string
	 */
	private function render_meta_information( WP_Post $post, array $attributes, ?string $actions_markup = null ): string {
		$duration             = get_post_meta( $post->ID, '_vkbm_duration_minutes', true );
		$price                = get_post_meta( $post->ID, '_vkbm_base_price', true );
		$reservation_day_type = (string) get_post_meta( $post->ID, '_vkbm_reservation_day_type', true );
		$other_conditions     = trim( Service_Menu_Texts::get_other_conditions( (int) $post->ID ) );
		// #485: 「すべて」かどうかの判定のみここで取得する。担当できるリソース ID の解決
		// （get_assignable_staff_ids()）は、名前一覧を表示する分岐に入ってから行う。
		// ここで無条件に呼ぶと、「すべて」のとき（＝担当できるリソースが最も多いとき）に
		// 空配列が入り、変数名（担当できるリソース ID）と中身が食い違うため
		// （安藤レビュー MEDIUM）。
		$is_all_staff = Service_Menu_Post_Type::is_all_staff_assigned( $post->ID );
		// #392: 指名を使うかどうかの判定。このメソッド内の複数箇所（#485 の表示分岐・#392 由来の
		// 定員表示ゲート）から参照するため、ここで1回だけ取得して共有する。同じ値を持つ変数を
		// 分岐ごとに別名で持つと、後から片方にだけ条件を足したときに静かに食い違うため
		// （安藤レビュー LOW）。
		$is_nomination_menu = Staff_Editor::is_nomination_enabled_for_menu( $post->ID );

		// 泊のプランかどうか。チェックイン表示と開始時間の非表示（#602）の両方で使うため1回だけ判定する。
		$is_night_unit  = Service_Menu_Post_Type::is_night_unit( $post->ID );
		$items          = array();
		$price_markup   = '';
		$resource_label = $this->get_resource_label_menu();

		if ( $is_night_unit ) {
			// 泊のプランは所要時間の代わりにチェックイン／チェックアウトの時刻を出す。
			// チェックアウトは最終宿泊日の翌日の時刻なので「翌」を添える。
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html__( 'Check-in', 'vk-booking-manager' ),
				esc_html( $this->format_start_time_for_card( Service_Menu_Post_Type::get_check_in_time( $post->ID ) ) )
			);
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html__( 'Check-out', 'vk-booking-manager' ),
				esc_html(
					sprintf(
						/* translators: %s: check-out time (the day after the last night). */
						__( 'Next day %s', 'vk-booking-manager' ),
						$this->format_start_time_for_card( Service_Menu_Post_Type::get_check_out_time( $post->ID ) )
					)
				)
			);
		} elseif ( is_numeric( $duration ) && (int) $duration > 0 ) {
			$duration_value = sprintf(
				/* translators: %d: duration in minutes */
				__( '%d minutes', 'vk-booking-manager' ),
				(int) $duration
			);
			// Use the shared helper for the configurable duration label.
			// 共通ヘルパーを使用して所要時間ラベルを取得します。
			$duration_heading = vkbm_get_duration_label();
			$items[]          = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html( $duration_heading ),
				esc_html( $duration_value )
			);
		}

		// 固定の開始時間（_vkbm_fixed_start_times）が設定されていれば表示する。
		// 管理画面「Fixed start times」で入力された HH:MM 形式の文字列配列を想定する。
		// 泊のプランは編集画面でこの欄が隠れるだけで値が残るため、残っていても読まない（#602）。
		$start_times = $is_night_unit
			? array()
			: get_post_meta( $post->ID, '_vkbm_fixed_start_times', true );
		$start_times = is_array( $start_times ) ? $start_times : array();
		// 各要素を文字列化・トリムし、空文字を除外して詰め直す（保存順は維持する）。
		$start_times = array_values(
			array_filter(
				array_map(
					static function ( $start_time ): string {
						return trim( (string) $start_time );
					},
					$start_times
				),
				static function ( string $start_time ): bool {
					return '' !== $start_time;
				}
			)
		);

		// 1件以上ある場合のみ開始時間の項目を追加する（自由予約メニューでは出さない）。
		if ( ! empty( $start_times ) ) {
			// カード表示用に時の先頭の 0 を外してから、各時刻を個別にエスケープする。
			$display_start_times = array_map( array( $this, 'format_start_time_for_card' ), $start_times );
			$escaped_times       = array_map( 'esc_html', $display_start_times );
			// 区切りの直前をノーブレークスペースで固定し、狭幅で折り返した際に
			// 記号「/」だけが次行の行頭へ孤立しないようにする（改行は「/ 」の後でのみ起こる）。
			// 各時刻は esc_html 済み・区切りは固定リテラルのため、dd へはそのまま出力する。
			$start_times_markup = implode( '&nbsp;/ ', $escaped_times );
			$items[]            = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html__( 'Start time', 'vk-booking-manager' ),
				$start_times_markup
			);
		}

		// このメニューで指名機能が無効の場合、担当可能スタッフの表示をスキップする。
		// #391: サイト全体の判定からメニュー単位の判定へ置き換え。
		// #485: 「すべてのリソースが担当できる」のメニューは、名前を並べず「すべての〇〇」と1語で表示する
		// （人数が増えたときカードの行が延々と長くならないようにするため）。
		if ( $is_all_staff && $is_nomination_menu ) {
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html( $resource_label ),
				esc_html( Service_Menu_Post_Type::get_all_staff_label() )
			);
		} elseif ( $this->lists_assigned_staff_names( $post->ID ) ) {
			// #485: 「すべて」ではない個別選択のときだけ、担当できるリソース ID を解決する
			// （変数名どおり「担当できるリソース ID の配列」として使うため。安藤レビュー MEDIUM）。
			$staff_ids = Service_Menu_Post_Type::get_assignable_staff_ids( $post->ID );

			if ( ! empty( $staff_ids ) ) {
				// 公開中のリソースID（menu_order → タイトルの並び・リクエスト内キャッシュ済み）のうち、
				// このメニューが担当できるものだけを残す。非公開・削除済みのIDは公開中一覧に無いため除外される。
				// 投稿と翻訳メタは描画前に prime_assigned_staff_post_caches() で先読みする。
				$assigned_published_ids = array_values(
					array_intersect(
						Service_Menu_Post_Type::get_published_resource_ids(),
						$staff_ids
					)
				);

				// render_menu_card() を単独で使う経路でも、投稿と翻訳メタをまとめて読む。
				// 先読み済みなら追加の問い合わせは発生しない。
				if ( ! empty( $assigned_published_ids ) ) {
					_prime_post_caches( $assigned_published_ids, false, true );
				}

				$names = array_values(
					array_filter(
						array_map(
							array( \VKBookingManager\Multilingual\Resource_Texts::class, 'get_title' ),
							$assigned_published_ids
						),
						static function ( string $name ): bool {
							return '' !== $name;
						}
					)
				);

				if ( ! empty( $names ) ) {
					$items[] = sprintf(
						'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
						esc_html( $resource_label ),
						esc_html( implode( ', ', $names ) )
					);
				}
			}
		}

		// 提供期間が設定されていれば、予約可能日の前に表示する。
		$service_period = Service_Period::get_period( $post->ID );
		// 日付ごとに折り返さない塊にした HTML（エスケープ済み）で出す（幅が狭いときに日付の途中で改行しないため）。
		$is_single_period     = 'single' === Service_Period::get_mode( $post->ID );
		$single_date          = $is_single_period ? Service_Period::format_single_date( $service_period['start'] ) : '';
		$service_period_label = $is_single_period ? ( '' !== $single_date ? '<span class="vkbm-service-period__date">' . esc_html( $single_date ) . '</span>' : '' ) : Service_Period::format_label_html( $service_period['start'], $service_period['end'] );
		if ( '' !== $service_period_label ) {
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				( $is_single_period ? esc_html__( 'Event date', 'vk-booking-manager' ) : esc_html__( 'Service period', 'vk-booking-manager' ) ),
				$service_period_label
			);
		}

		if ( ! $is_single_period && '' !== $reservation_day_type ) {
			// 種別→ラベルの写像は共有ヘルパーに集約している。
			$reservation_day_label = Reservation_Day::label( $reservation_day_type );

			if ( '' !== $reservation_day_label ) {
				$items[] = sprintf(
					'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
					esc_html__( 'Reservation date', 'vk-booking-manager' ),
					esc_html( $reservation_day_label )
				);
			}
		}

		if ( '' !== $other_conditions ) {
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html( vkbm_get_other_conditions_label() ),
				wp_kses_post( nl2br( esc_html( $other_conditions ) ) )
			);
		}

		// 予約枠の定員（_vkbm_max_capacity）を表示する。
		// 1枠あたりの最大予約受付数が 2 以上の複数人前提のメニューのときだけ、
		// 最少催行人数の直前にメタ項目を追加する。max が 1 または未設定（実質 1）の
		// 単独予約前提のメニューでは従来どおり表示しない。
		//
		// #392: 指名を使うメニューを「1枠1組（貸切）」として扱う仕様変更に伴い、定員（＝1組の最大人数）
		// は指名を使うメニューでも意味のある値になったため、is_multi_guest_available_for_menu() から
		// 「指名OFF」条件を外した（#412 A-1 時点の「指名ONでは常に1対1へ無視される」という前提は
		// もう成り立たない）。一方、最少催行人数（複数の別々の予約が相乗りして「催行確定」に達するという
		// 概念）は指名を使うメニュー（常に1枠1組）では成立しないため、$min_capacity_available で
		// 明示的に指名OFFを条件に加え、定員・料金区分とは別ゲートにしている。
		//
		// 予約枠の定員の実際の値は Availability_Service::get_menu_max_capacity() が
		// 「Pro版・予約枠の定員機能ON」のみで決定しており、_vkbm_allow_multiple_guests
		// （1予約あたりの人数入力欄の可否）には依存しない（同一枠に複数の別々の予約が入る「相乗り」
		// 自体は、1予約で複数人を指定できるかとは独立した機能のため）。よって定員の表示ゲートも
		// 同じ条件に揃える……が、指名を使うメニューだけは例外（#392）。指名を使う
		// メニューの定員は「1件の予約で申し込める人数」の意味に変わり、実際に申し込める人数は
		// resolve_guests() / get_max_guests() 経由で _vkbm_allow_multiple_guests に完全従属する
		// （このメタがOFFなら実際には1名しか申し込めない）。そのため指名を使うメニューに限り、
		// $slot_capacity_displayable でこのメタも要求し、「定員3名」と表示されるのに実際は
		// 1名しか申し込めないという食い違いを防ぐ。指名を使わないメニューでは定員＝相乗り人数
		// そのものでありこのメタとは独立のため、この追加条件は課さない（従来どおり）。
		// 一方、料金区分（_vkbm_price_tiers）の実際の適用は resolve_menu_price_tiers() が
		// 上記に加えて _vkbm_allow_multiple_guests と「実効定員が2以上」（#320）も必須にしているため、
		// 表示側もそれに揃える（#412 F-1: 定員条件が抜けていると、定員を2以上→1へ戻す保存だけで
		// 料金区分が基本料金へフォールバックしたにもかかわらず、カードには区分表が残ってしまう）。
		// なお resolve_menu_price_tiers() のもう1条件（count_menu_staff >= 1）は、スタッフ未割当の
		// メニューはそもそも予約できないため表示ゲートには揃えない（安藤さんの判断）。
		// #515: 「料金区分が実際に適用されるか」の判定（$slot_capacity_available・max_capacity>=2・
		// _vkbm_allow_multiple_guests・区分1件以上）は Price_Tiers::is_menu_using_price_tiers() に
		// 集約し、後段でこのメソッドを直接呼ぶ。管理画面のサービスメニュー一覧の料金列も同じメソッドを使う。
		$max_capacity            = (int) get_post_meta( $post->ID, '_vkbm_max_capacity', true );
		$min_capacity            = (int) get_post_meta( $post->ID, '_vkbm_min_capacity', true );
		$slot_capacity_available = Staff_Editor::is_multi_guest_available_for_menu( $post->ID );
		// #392: 指名を使うメニューは、複数人一括予約の許可フラグ（_vkbm_allow_multiple_guests）が
		// OFFなら実際には1名しか申し込めないため、定員表示自体を出さない。指名を使わないメニューは
		// このメタと独立（定員＝相乗り人数）のため、従来どおり $slot_capacity_available のみで判定する。
		$slot_capacity_displayable = $slot_capacity_available
			&& (
				! $is_nomination_menu
				// 1ツアーあたりのメニューは複数人一括予約を常に許可として扱う（#1002）。
				|| Service_Menu_Post_Type::is_price_per_booking( $post->ID )
				|| (bool) get_post_meta( $post->ID, '_vkbm_allow_multiple_guests', true )
			);
		// #392: 最少催行人数は指名を使うメニューでは意味を持たないため、定員・料金区分とは別に
		// 「指名OFF」を明示的に要求する（残数・催行状態をフロントで表示しない要件と同じ理由）。
		// #968: 「貸し切り予約」ONのメニューも最初の1件で枠が閉じ、最少催行人数は受付制限として働く
		// （催行状態のしきい値ではない）ため、指名を使うメニューと同じく非表示にする。
		// #1109: 1室1泊あたりのプランは人数で受付を制限しないため、保存値が残っていても非表示にする
		// （Availability_Service::get_menu_min_capacity()・get_menu_nomination_min_guests() と同じ判定）。
		$min_capacity_available = $slot_capacity_available && ! $is_nomination_menu
			&& ! Service_Menu_Post_Type::is_night_price_per_room( $post->ID )
			&& ! ( new Availability_Service() )->is_menu_exclusive_when_booked( $post );
		$guests_unit            = ( $slot_capacity_displayable && $max_capacity >= 2 ) || ( $min_capacity_available && $min_capacity >= 2 )
			? Service_Menu_Post_Type::resolve_menu_guests_labels( $post->ID )['guests_unit_label']
			: '';
		if ( $slot_capacity_displayable && $max_capacity >= 2 ) {
			// #392: 指名を使うメニューは「1組の最大人数」、使わないメニューは従来どおり
			// 「予約枠の定員」とラベルを出し分ける。同じ数値でも「相乗りできる人数」なのか
			// 「1組（貸切）の最大人数」なのかは意味が異なるため、利用者が見分けられるようにする。
			// 管理画面（Service_Menu_Editor）の説明文と言い回しを揃えている。
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				$is_nomination_menu
					? esc_html__( 'Maximum group size', 'vk-booking-manager' )
					: ( Service_Menu_Post_Type::is_price_per_booking( $post->ID )
						? esc_html__( 'Maximum guests per tour', 'vk-booking-manager' )
						: esc_html__( 'Time slot capacity', 'vk-booking-manager' ) ),
				esc_html( vkbm_format_guests_count( $max_capacity, $guests_unit ) )
			);
		}

		// 最少催行人数（_vkbm_min_capacity）を表示する。
		// 1枠あたりの最大予約受付数（_vkbm_max_capacity）が 2 以上、かつ最少催行人数が 2 以上の
		// 複数人前提のメニューのときだけ、定員の直後に項目を追加する。
		// max が 1 または未設定（実質 1）、min が 0/1（制約なし or 単独でも催行）の場合は従来どおり表示しない。
		// #392: 指名を使うメニュー・1室1泊あたりのプラン（#1109）では常に非表示にする（$min_capacity_available 参照）。
		if ( $min_capacity_available && $max_capacity >= 2 && $min_capacity >= 2 ) {
			// 値は数量整形ヘルパーで「整数＋単位」（例: 2名 / 2 guests）に揃える。
			$items[] = sprintf(
				'<div class="vkbm-menu-loop__card-meta-item"><dt>%1$s</dt><dd>%2$s</dd></div>',
				esc_html__( 'Minimum participants to confirm', 'vk-booking-manager' ),
				esc_html( vkbm_format_guests_count( $min_capacity, $guests_unit ) )
			);
		}

		// 料金区分（_vkbm_price_tiers）が設定されていれば、単一料金ではなく区分一覧を表示する（排他）。
		// 区分が無い場合のみ従来どおり基本料金の単一表示にフォールバックする。
		// #515: 「料金区分で設定されているか」の判定は Price_Tiers::is_menu_using_price_tiers() に
		// 集約し、管理画面のサービスメニュー一覧の料金列（Service_Menu_Post_Type::render_admin_columns()）
		// と同じ判定を使う。
		$price_tiers_raw = get_post_meta( $post->ID, '_vkbm_price_tiers', true );
		$lodging_rows    = Lodging_Price_Display::get_menu_price_rows( $post->ID );
		if ( Service_Menu_Post_Type::is_price_hidden( $post->ID ) ) {
			$price_markup = '';
		} elseif ( array() !== $lodging_rows ) {
			// 日によって料金が変わる泊のプランは、最安＋「〜」で表記する（料金区分があれば区分ごとに並べる）。
			$price_markup = $this->render_lodging_price_card( $post->ID, $lodging_rows );
		} elseif ( Price_Tiers::is_menu_using_price_tiers( $post->ID ) ) {
			$price_markup = $this->render_price_tiers( Price_Tiers::normalize_tiers( $price_tiers_raw ) );
		} elseif ( is_numeric( $price ) && (int) $price >= 0 ) {
			// #858: 税込みラベルは金額の横ではなく、金額の下に右寄せで別行表示する（料金区分一覧と同じ見た目）。
			// 1ツアーあたりのメニューだけ「¥30,000 / 1ツアー」と単位を付ける（1名あたりは金額だけの表示のまま）。
			// 「◯名まで」は自動で出さない。
			$price_html   = Service_Menu_Post_Type::is_price_per_booking( $post->ID )
				? Public_Price_Display::format_price_with_unit_html(
					(int) $price,
					false,
					Booking_Price_Display::get_unit_label()
				)
				: esc_html( Public_Price_Display::format_currency( (int) $price ) );
			$price_markup = sprintf(
				'<div class="vkbm-menu-loop__card-price">%s</div>%s',
				wp_kses_post( $price_html ),
				$this->render_card_tax_note()
			);
		}

		$meta_markup = '';
		if ( ! empty( $items ) ) {
			$meta_markup = sprintf(
				'<dl class="vkbm-menu-loop__card-meta">%s</dl>',
				implode( '', $items )
			);
		}

		// 呼び出し元から渡されていればそれを使う（render_card_body 側で生成済み）。
		// 渡されていない場合のみここで生成する（後方互換）。
		if ( null === $actions_markup ) {
			$actions_markup = $this->render_actions( $post, $attributes );
		}

		// サブ画像（#623）は、スペック表の直下に出す。0枚なら空文字になる。
		$gallery_markup = $this->render_gallery( $post );

		if ( '' === $meta_markup && '' === $price_markup && '' === $actions_markup && '' === $gallery_markup ) {
			return '';
		}

		$side_markup = implode( '', array_filter( array( $price_markup, $actions_markup ) ) );
		if ( '' !== $side_markup ) {
			$side_markup = sprintf( '<div class="vkbm-menu-loop__card-meta-side">%s</div>', $side_markup );
		}

		return sprintf(
			'<div class="vkbm-menu-loop__card-meta-wrap"><div class="vkbm-menu-loop__card-meta-main">%1$s%3$s</div>%2$s</div>',
			$meta_markup,
			$side_markup,
			$gallery_markup
		);
	}

	/**
	 * カードに表示する開始時間の時部分から先頭の 0 を外す。
	 *
	 * HH:MM 形式に一致しない値は、既存の表示を維持するため変換しない。
	 *
	 * @param string $start_time 開始時間。
	 * @return string カード表示用の開始時間。
	 */
	private function format_start_time_for_card( string $start_time ): string {
		if ( ! preg_match( '/^(\d{2}):(\d{2})$/', $start_time, $matches ) ) {
			return $start_time;
		}

		return sprintf( '%d:%s', (int) $matches[1], $matches[2] );
	}

	/**
	 * Render action buttons.
	 *
	 * @param WP_Post             $post       Post object.
	 * @param array<string,mixed> $attributes Attributes.
	 * @return string
	 */
	private function render_actions( WP_Post $post, array $attributes ): string {
		$show_detail  = array_key_exists( 'showDetailButton', $attributes ) ? (bool) $attributes['showDetailButton'] : true;
		$show_reserve = ! empty( $attributes['showReserveButton'] );

		$buttons = array();

		$use_detail_page = '1' === (string) get_post_meta( $post->ID, self::META_USE_DETAIL_PAGE, true );

		if ( $show_detail && $use_detail_page ) {
			$settings = $this->get_provider_settings();
			$label    = trim( (string) ( $settings['menu_loop_detail_button_label'] ?? '' ) );
			if ( '' === $label ) {
				$label = __( 'View details', 'vk-booking-manager' );
			}

			$buttons[] = sprintf(
				'<a class="vkbm-menu-loop__button vkbm-button vkbm-button__primary" href="%1$s">%2$s</a>',
				esc_url( $this->detail_link->get_detail_url( $post, $this->get_detail_link_query( $attributes ) ) ),
				esc_html( $label )
			);
		}

		if ( $show_reserve ) {
			// 予約ボタンは共通ヘルパーで描画し、予約ブロックと挙動・見た目を統一する。
			// メニューループ固有のクラスは extra_classes として渡す。
			// 予約ページ未設定時の代替リンクとしてプラン投稿のパーマリンクを使う。
			// 同じ「予約」リンクが複数並ぶため、アクセシブルネームにプラン名を含めて
			// リンクの目的（どのプランの予約か）を明確にする。
			$reserve_button = $this->reservation_button_renderer->render_button(
				$post,
				array(
					'label'             => trim( (string) ( $this->get_provider_settings()['menu_loop_reserve_button_label'] ?? '' ) ),
					'extra_classes'     => 'vkbm-menu-loop__button vkbm-menu-loop__button--reserve',
					'fallback_url'      => (string) get_permalink( $post ),
					'accessible_suffix' => Service_Menu_Texts::get_title( $post ),
				)
			);

			if ( '' !== $reserve_button ) {
				$buttons[] = $reserve_button;
			}
		}

		if ( empty( $buttons ) ) {
			return '';
		}

		return sprintf(
			'<div class="vkbm-menu-loop__actions vkbm-buttons vkbm-buttons__right">%s</div>',
			implode( '', $buttons )
		);
	}

	/**
	 * Render category chips.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function render_categories( WP_Post $post ): string {
		$terms = get_the_terms( $post, Service_Menu_Post_Type::TAXONOMY );

		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return '';
		}

		$list = array_map(
			static function ( $term ): string {
				return sprintf( '<li>%s</li>', esc_html( $term->name ) );
			},
			$terms
		);

		return sprintf(
			'<ul class="vkbm-menu-loop__card-categories">%s</ul>',
			implode( '', $list )
		);
	}

	/**
	 * 日によって料金が変わる泊のプランの料金を、テキスト表示用のマークアップにする。
	 *
	 * 料金区分が無ければ「¥7,000〜 / 1名・1泊」の 1 つ、区分があれば「区分名 ¥7,000〜 / 1名・1泊」を区分ごとに並べる。
	 *
	 * @param int                                                         $menu_id サービスメニューの投稿ID。
	 * @param array<int, array{label: string, price: int, is_from: bool}> $rows    Lodging_Price_Display::get_menu_price_rows() の結果。
	 * @return string マークアップ（呼び出し側で wp_kses_post を通す）。
	 */
	private function render_lodging_price_rows( int $menu_id, array $rows ): string {
		$price_unit = Service_Menu_Post_Type::get_night_price_unit( $menu_id );
		$parts      = array();
		foreach ( $rows as $row ) {
			$text = Public_Price_Display::format_lodging_price_with_unit_html(
				$row['price'],
				$row['is_from'],
				Lodging_Price_Display::format_unit_label( $price_unit )
			);
			if ( '' !== $row['label'] ) {
				$text = esc_html( $row['label'] ) . ' ' . $text;
			}
			$parts[] = $text;
		}

		return $this->append_tax_label( implode( ' / ', $parts ) );
	}

	/**
	 * 日によって料金が変わる泊のプランの料金を、カード表示用のマークアップにする。
	 *
	 * 料金区分が無ければ 1 つの料金、区分があれば区分ごとの dl リストにする。金額は「¥7,000〜 / 1名・1泊」の形。
	 *
	 * @param int                                                         $menu_id サービスメニューの投稿ID。
	 * @param array<int, array{label: string, price: int, is_from: bool}> $rows    Lodging_Price_Display::get_menu_price_rows() の結果。
	 * @return string マークアップ。
	 */
	private function render_lodging_price_card( int $menu_id, array $rows ): string {
		$price_unit = Service_Menu_Post_Type::get_night_price_unit( $menu_id );
		$texts      = array();
		foreach ( $rows as $row ) {
			$texts[] = Public_Price_Display::format_lodging_price_with_unit_html(
				$row['price'],
				$row['is_from'],
				Lodging_Price_Display::format_unit_label( $price_unit )
			);
		}

		// 料金区分が無い（基本料金の 1 行だけ）ときは、今の単一料金と同じ見た目にする。
		if ( 1 === count( $rows ) && '' === $rows[0]['label'] ) {
			// #858: 税込みラベルは金額の横ではなく、金額の下に右寄せで別行表示する。
			return sprintf(
				'<div class="vkbm-menu-loop__card-price">%s</div>%s',
				wp_kses_post( $texts[0] ),
				$this->render_card_tax_note()
			);
		}

		return $this->render_price_tiers( $rows, $texts );
	}

	/**
	 * エスケープ済みの料金表記の後ろに、税込みラベルを付ける。
	 *
	 * @param string $escaped_price エスケープ済みの料金表記。
	 * @return string 税込みラベルを付けた料金表記。ラベルが無ければそのまま返す。
	 */
	private function append_tax_label( string $escaped_price ): string {
		$tax_label = VKBM_Helper::get_tax_included_label();

		if ( '' === $tax_label ) {
			return $escaped_price;
		}

		return sprintf(
			/* translators: 1: price, 2: tax-included label */
			'%1$s<span class="vkbm-menu-loop__card-price-tax">%2$s</span>',
			$escaped_price,
			esc_html( $tax_label )
		);
	}

	/**
	 * カード表示で、金額の下に右寄せで出す税込みラベルの行を生成する。
	 *
	 * 料金区分の一覧（render_price_tiers()）の末尾と同じクラスを使い、見た目をそろえる。
	 *
	 * @return string `<p>` 要素。税込みラベルが空のときは空文字列。
	 */
	private function render_card_tax_note(): string {
		$tax_label = VKBM_Helper::get_tax_included_label();
		if ( '' === $tax_label ) {
			return '';
		}

		return sprintf(
			'<p class="vkbm-menu-loop__card-prices-tax">%s</p>',
			esc_html( $tax_label )
		);
	}

	/**
	 * テキスト表示用に、税込みラベルを付けた金額の文字列を生成する。
	 *
	 * @param int $base_price 基本料金（税込）。
	 * @return string
	 */
	private function format_price_display( int $base_price ): string {
		return $this->append_tax_label( esc_html( Public_Price_Display::format_currency( $base_price ) ) );
	}

	/**
	 * 料金区分の一覧マークアップを生成する。
	 *
	 * 区分名（dt）と料金（dd）を両端揃えの dl リストで表示する。
	 * 金額は単一料金と同じトーンで強調し、税込みラベルは各行ではなく
	 * 一覧の末尾に 1 回だけ付ける。区分は件数によらず全件を縦に並べて表示する。
	 *
	 * @param array<int, array{label: string, price: int}> $tiers         正規化済みの料金区分。
	 * @param array<int, string>                           $price_texts   金額の代わりに出す表記（エスケープ済みのマークアップ。任意。区分の並び順で指定する。泊のプランの「¥7,000〜 / 1名・1泊」用）。
	 * @return string 料金区分一覧の HTML。区分が無い場合は空文字列。
	 */
	private function render_price_tiers( array $tiers, array $price_texts = array() ): string {
		if ( empty( $tiers ) ) {
			return '';
		}

		$rows = array();
		foreach ( array_values( $tiers ) as $index => $tier ) {
			// ラベル・料金はいずれも正規化済みだが、出力時に改めてエスケープする。
			$label = isset( $tier['label'] ) ? (string) $tier['label'] : '';
			$price = isset( $tier['price'] ) ? (int) $tier['price'] : 0;
			$text  = $price_texts[ $index ] ?? esc_html( Public_Price_Display::format_currency( $price ) );

			$rows[] = sprintf(
				'<div class="vkbm-menu-loop__card-prices-row"><dt class="vkbm-menu-loop__card-prices-label">%1$s</dt><dd class="vkbm-menu-loop__card-prices-value">%2$s</dd></div>',
				esc_html( $label ),
				wp_kses_post( $text )
			);
		}

		// 税込みラベルは各行ではなく一覧の末尾に 1 回だけ表示する。
		$tax_markup = $this->render_card_tax_note();

		return sprintf(
			// スクリーンリーダー向けに、この dl が料金一覧であることを aria-label で明示する。
			'<dl class="vkbm-menu-loop__card-prices" aria-label="%1$s">%2$s</dl>%3$s',
			esc_attr__( 'Prices', 'vk-booking-manager' ),
			implode( '', $rows ),
			$tax_markup
		);
	}

	/**
	 * Default attribute set matching block settings.
	 *
	 * @return array<string,mixed>
	 */
	private function get_default_attributes(): array {
		return array(
			'showImage'         => true,
			'imageAspectRatio'  => 'content',
			'showExcerpt'       => true,
			'showMeta'          => true,
			'showCategories'    => true,
			'displayMode'       => 'card',
			'groupFilterMode'   => 'all',
			'selectedGroupIds'  => array(),
			'hideGroupTitle'    => false,
			'showDetailButton'  => true,
			'showReserveButton' => true,
		);
	}

	/**
	 * Retrieve provider settings from the repository (cached per request).
	 *
	 * @return array<string,mixed>
	 */
	private function get_provider_settings(): array {
		if ( null === $this->provider_settings ) {
			$settings                = $this->settings_repository->get_settings();
			$this->provider_settings = is_array( $settings ) ? $settings : array();
		}

		return $this->provider_settings;
	}

	/**
	 * 現在の利用者が投稿を編集できるときだけ、カードと詳細見出しで共有する編集リンクを返す。
	 *
	 * @param WP_Post $post サービスメニュー投稿。
	 * @return string 編集リンクの HTML。権限がない場合は空文字。
	 */
	public function get_menu_edit_link_markup( WP_Post $post ): string {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_post', $post->ID ) ) {
			return '';
		}

		$edit_link = get_edit_post_link( $post->ID, '' );
		if ( empty( $edit_link ) ) {
			return '';
		}

		return sprintf(
			'<span class="vkbm-menu-loop__edit-link"><a href="%1$s">%2$s</a></span>',
			esc_url( $edit_link ),
			esc_html__( 'Edit', 'vk-booking-manager' )
		);
	}

	/**
	 * Get menu-loop label for staff availability.
	 *
	 * Returns the menu card label for staff availability.
	 * メニューループの担当可能スタッフ用ラベルを返します。
	 *
	 * @return string
	 */
	private function get_resource_label_menu(): string {
		// カードごとに設定を読み直さないよう、最初に取得した結果を覚える。
		if ( null === $this->resource_label_menu ) {
			$this->resource_label_menu = vkbm_get_resource_label_menu();
		}

		return $this->resource_label_menu;
	}


	/**
	 * Render empty state markup.
	 *
	 * @param string              $message    Message.
	 * @param string              $loop_id    Loop identifier.
	 * @param array<string,mixed> $attributes Attributes.
	 * @return string
	 */
	private function render_empty_state( string $message, string $loop_id, array $attributes ): string {
		$style_attr = $this->build_wrapper_style( $attributes );

		return sprintf(
			'<div class="vkbm-menu-loop wp-block-vk-booking-manager-menu-loop vkbm-menu-loop--empty" data-loop-id="%1$s"%2$s><div class="vkbm-alert vkbm-alert__warning vkbm-menu-loop__empty text-center">%3$s</div></div>',
			esc_attr( $loop_id ),
			$style_attr,
			esc_html( $message )
		);
	}

	/**
	 * Render warning notice.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private function render_notice( string $message ): string {
		return sprintf(
			'<div class="vkbm-menu-loop wp-block-vk-booking-manager-menu-loop vkbm-menu-loop--notice"><p class="vkbm-alert vkbm-alert__warning vkbm-menu-loop__empty text-center">%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * Extract filters from request.
	 *
	 * @param string $loop_id Loop identifier.
	 * @return array{staff:int,category:int,keyword:string}
	 */
	private function get_filters_from_request( string $loop_id ): array {
		$staff    = 0;
		$category = 0;
		$keyword  = '';

		if ( '' === $loop_id ) {
			return compact( 'staff', 'category', 'keyword' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Search params are public.
		$request_data = isset( $_GET[ self::REQUEST_KEY ] ) ? map_deep( wp_unslash( $_GET[ self::REQUEST_KEY ] ), 'sanitize_text_field' ) : null;

		if ( ! is_array( $request_data ) || ! isset( $request_data[ $loop_id ] ) || ! is_array( $request_data[ $loop_id ] ) ) {
			return compact( 'staff', 'category', 'keyword' );
		}

		$target = $request_data[ $loop_id ];
		if ( isset( $target['staff'] ) ) {
			$staff = max( 0, (int) $target['staff'] );
		}
		if ( isset( $target['category'] ) ) {
			$category = absint( $target['category'] );
		}
		if ( isset( $target['keyword'] ) ) {
			$keyword = sanitize_text_field( (string) $target['keyword'] );
		}

		return array(
			'staff'    => $staff,
			'category' => $category,
			'keyword'  => $keyword,
		);
	}

	/**
	 * Sanitize identifier.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function sanitize_identifier( string $value ): string {
		$value = strtolower( trim( $value ) );
		return preg_replace( '/[^a-z0-9_-]/', '', $value ) ?? '';
	}

	/**
	 * Clamp integer to range.
	 *
	 * @param int $value   Value.
	 * @param int $min     Minimum.
	 * @param int $max     Maximum.
	 * @return int
	 */
	private function clamp_int( int $value, int $min, int $max ): int {
		return max( $min, min( $max, $value ) );
	}

	/**
	 * Normalize ORDER BY value.
	 *
	 * @param string $order_by Raw value.
	 * @return string
	 */
	private function normalize_order_by( string $order_by ): string {
		$allowed = array( 'menu_order', 'title', 'date', 'modified', 'rand' );

		return in_array( $order_by, $allowed, true ) ? $order_by : 'menu_order';
	}

	/**
	 * Normalize order direction.
	 *
	 * @param string $order Raw value.
	 * @return string
	 */
	private function normalize_order( string $order ): string {
		$order = strtoupper( $order );

		return in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'ASC';
	}
}
