<?php
/**
 * サービスメニューの詳細ページ用ブロックパターンを登録する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Patterns;

use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use WP_Block_Type_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * このディレクトリのパターンファイル（1 ファイル 1 パターン）とカテゴリーを登録する。
 */
class Block_Patterns {

	/**
	 * パターンとカテゴリーのスラッグの接頭辞。
	 */
	public const SLUG_PREFIX = 'vk-booking-manager';

	/**
	 * パターンで使うブロック用のスタイルのハンドル。
	 */
	public const STYLE_HANDLE = 'vkbm-block-patterns';

	/**
	 * パターンファイルの先頭コメントから読み取る項目。
	 *
	 * キーは register_block_pattern() に渡す引数名、値は先頭コメントの項目名。
	 */
	public const HEADERS = array(
		'title'       => 'Title',
		'slug'        => 'Slug',
		'description' => 'Description',
		'categories'  => 'Categories',
		'keywords'    => 'Keywords',
		'layout'      => 'Layout',
		'images'      => 'Images',
		'scope'       => 'Scope',
	);

	/**
	 * パターンファイルを置いたディレクトリ。
	 *
	 * @var string
	 */
	private $patterns_dir;

	/**
	 * コンストラクタ。
	 *
	 * @param string $patterns_dir パターンファイルを置いたディレクトリの絶対パス。
	 */
	public function __construct( string $patterns_dir = __DIR__ ) {
		$this->patterns_dir = $patterns_dir;
	}

	/**
	 * フックを登録する。
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_categories' ) );
		add_action( 'init', array( $this, 'register_block_styles' ) );
		// VK Blocks のブロックは init の優先度 99 で登録される。ブロックの有無を判定するため、99 以下に戻さないこと。
		add_action( 'init', array( $this, 'register_patterns' ), 100 );
	}

	/**
	 * パターンカテゴリーの一覧を返す。
	 *
	 * @return array<string,string> スラッグをキー、表示名を値にした配列。
	 */
	public static function get_categories(): array {
		return array(
			self::SLUG_PREFIX . '-full-page'    => __( '[ VKBM ] Full page', 'vk-booking-manager' ),
			self::SLUG_PREFIX . '-introduction' => __( '[ VKBM ] Introduction and features', 'vk-booking-manager' ),
			self::SLUG_PREFIX . '-flow'         => __( '[ VKBM ] Flow and schedule', 'vk-booking-manager' ),
			self::SLUG_PREFIX . '-overview'     => __( '[ VKBM ] Overview and basic information', 'vk-booking-manager' ),
			self::SLUG_PREFIX . '-options'      => __( '[ VKBM ] Options and cancellation', 'vk-booking-manager' ),
			self::SLUG_PREFIX . '-faq'          => __( '[ VKBM ] FAQ and notes', 'vk-booking-manager' ),
		);
	}

	/**
	 * パターンで使う仮の画像の URL を返す。
	 *
	 * @return string 画像の URL（出力用のエスケープはしていない）。
	 */
	public static function get_placeholder_image_url(): string {
		return VKBM_PLUGIN_DIR_URL . 'assets/images/patterns/placeholder.png';
	}

	/**
	 * パターンカテゴリーを登録する。
	 */
	public function register_categories(): void {
		foreach ( self::get_categories() as $slug => $label ) {
			register_block_pattern_category( $slug, array( 'label' => $label ) );
		}
	}

	/**
	 * パターンで使うブロック用のスタイルを登録する。
	 *
	 * wp_enqueue_block_style() は、公開画面（予約ブロックの詳細表示を含む）とブロックエディターの両方で読み込む。
	 */
	public function register_block_styles(): void {
		$file = 'build/assets/css/vkbm-block-patterns.min.css';
		$path = VKBM_PLUGIN_DIR_PATH . $file;

		foreach ( array( 'core/table', 'core/columns', 'core/paragraph', 'core/list' ) as $block_name ) {
			wp_enqueue_block_style(
				$block_name,
				array(
					'handle' => self::STYLE_HANDLE,
					'src'    => VKBM_PLUGIN_DIR_URL . $file,
					'ver'    => file_exists( $path ) ? (string) filemtime( $path ) : VKBM_VERSION,
					// path を指定すると、コアが小さい CSS を HTML へ直接埋め込める。
					'path'   => $path,
				)
			);
		}
	}

	/**
	 * パターンファイルの絶対パスの一覧を返す。
	 *
	 * @return string[] 同じディレクトリのクラスファイル（class-*.php）を除いた PHP ファイル。
	 */
	public function get_pattern_files(): array {
		$files = glob( trailingslashit( $this->patterns_dir ) . '*.php' );
		if ( ! $files ) {
			return array();
		}

		return array_values(
			array_filter(
				$files,
				static function ( string $file ): bool {
					return 0 !== strpos( basename( $file ), 'class-' );
				}
			)
		);
	}

	/**
	 * 先頭コメントの項目を、register_block_pattern() に渡す引数に変換する。
	 *
	 * @param array<string,string> $headers get_file_data() で読み取った項目（キーは HEADERS のキー）。
	 * @return array<string,mixed>|null 引数（slug を含む）。Title か Slug が無い場合は null。
	 */
	public function build_pattern_args( array $headers ): ?array {
		if ( empty( $headers['title'] ) || empty( $headers['slug'] ) ) {
			return null;
		}

		// 先頭コメントの文字列は POT に拾われないため、各パターンファイルの宣言と同じ文脈で翻訳する。
		// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.LowLevelTranslationFunction -- 翻訳元の文字列はパターンファイル側で宣言している。
		$args = array(
			'slug'      => $headers['slug'],
			'title'     => translate_with_gettext_context( $headers['title'], 'Pattern title', 'vk-booking-manager' ),
			// サービスメニューの編集画面だけに出す。
			'postTypes' => array( Service_Menu_Post_Type::POST_TYPE ),
		);

		if ( ! empty( $headers['description'] ) ) {
			$args['description'] = translate_with_gettext_context( $headers['description'], 'Pattern description', 'vk-booking-manager' );
		}

		// カンマ区切りの項目を配列にする。
		foreach ( array( 'categories', 'keywords', 'layout' ) as $key ) {
			if ( ! empty( $headers[ $key ] ) ) {
				$args[ $key ] = array_values( array_filter( array_map( 'trim', explode( ',', $headers[ $key ] ) ) ) );
			}
		}

		if ( ! empty( $args['keywords'] ) ) {
			$args['keywords'] = array_map(
				static function ( string $keyword ): string {
					return translate_with_gettext_context( $keyword, 'Pattern keyword', 'vk-booking-manager' );
				},
				$args['keywords']
			);
		}
		// phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.LowLevelTranslationFunction

		// Images と Scope は、組み合わせの書き方を残すため文字列のまま渡す。
		foreach ( array( 'images', 'scope' ) as $key ) {
			if ( ! empty( $headers[ $key ] ) ) {
				$args[ $key ] = trim( $headers[ $key ] );
			}
		}

		return $args;
	}

	/**
	 * 本文で使っているブロックのうち、このサイトで登録されていないブロック名を返す。
	 *
	 * ブロックの開始コメントからブロック名だけを拾う。名前空間の無いブロックは core/ を補う。
	 *
	 * @param string $content ブロックのマークアップ。
	 * @return string[] 未登録のブロック名（本文に出てくる順、重複なし）。
	 */
	public function get_unregistered_block_names( string $content ): array {
		preg_match_all( '#<!--\s+wp:(?:([a-z][a-z0-9_-]*)/)?([a-z][a-z0-9_-]*)(?=\s)#', $content, $matches, PREG_SET_ORDER );

		$registry     = WP_Block_Type_Registry::get_instance();
		$unregistered = array();
		foreach ( $matches as $match ) {
			$name = ( '' !== $match[1] ? $match[1] : 'core' ) . '/' . $match[2];
			if ( ! $registry->is_registered( $name ) ) {
				$unregistered[] = $name;
			}
		}

		return array_values( array_unique( $unregistered ) );
	}

	/**
	 * パターンファイルを登録する。
	 *
	 * 未登録のブロックを 1 つでも使うパターンは、壊れた状態で挿入されないように登録しない。
	 *
	 * @return string[] 登録したパターンのスラッグ。
	 */
	public function register_patterns(): array {
		$registered = array();

		foreach ( $this->get_pattern_files() as $file ) {
			$args = $this->build_pattern_args( get_file_data( $file, self::HEADERS ) );
			if ( null === $args ) {
				continue;
			}

			// ファイルが出力したブロックのマークアップを本文にする。
			ob_start();
			include $file;
			$args['content'] = trim( (string) ob_get_clean() );

			if ( $this->get_unregistered_block_names( $args['content'] ) ) {
				continue;
			}

			$slug = $args['slug'];
			unset( $args['slug'] );

			if ( register_block_pattern( $slug, $args ) ) {
				$registered[] = $slug;
			}
		}

		return $registered;
	}
}
