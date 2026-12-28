<?php
/**
 * 予約画面ごとのカバー・グループ表示を制御する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_HTML_Tag_Processor;

/**
 * 保存済み HTML を変更せず、描画時だけ目印を加える。
 */
class Block_View_Visibility {
	private const ATTRIBUTE = 'vkbmHiddenViews';
	private const VIEWS     = array( 'list', 'detail', 'booking', 'confirm', 'auth', 'account' );

	/**
	 * フックを登録する。
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'register_block_type_args', array( $this, 'register_attribute' ), 11, 2 );
		add_filter( 'render_block', array( $this, 'add_visibility_class' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_view_styles' ) );
	}

	/**
	 * カバー・グループに隠す画面の属性を登録する。
	 *
	 * @param array<string, mixed> $args ブロック登録引数。
	 * @param string               $name ブロック名。
	 * @return array<string, mixed> 登録引数。
	 */
	public function register_attribute( array $args, string $name ): array {
		if ( ! in_array( $name, array( 'core/cover', 'core/group' ), true ) ) {
			return $args;
		}

		$args['attributes'][ self::ATTRIBUTE ] = array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		);
		return $args;
	}

	/**
	 * 許可した画面名だけを取り出す。
	 *
	 * @param mixed $value 保存された属性値。
	 * @return string[] 隠す画面名。
	 */
	public function valid_hidden_views( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( $value, static fn( $view ) => is_string( $view ) && in_array( $view, self::VIEWS, true ) ) ) );
	}

	/**
	 * 描画済みブロックの外側要素へ固定の目印クラスを加える。
	 *
	 * @param string               $content 描画済み HTML。
	 * @param array<string, mixed> $block   解析済みブロック。
	 * @return string HTML。
	 */
	public function add_visibility_class( string $content, array $block ): string {
		$name = $block['blockName'] ?? '';
		if ( ! in_array( $name, array( 'core/cover', 'core/group' ), true ) || '' === $content || is_admin() ) {
			return $content;
		}

		$hidden = $this->valid_hidden_views( $block['attrs'][ self::ATTRIBUTE ] ?? null );
		if ( array() === $hidden ) {
			return $content;
		}

		// SVG 内の自己終了タグの後ろは HTML API が読み飛ばすため、class 属性の値を直接調べる。
		// 判定に失敗した場合も、予約画面を守るため隠さない。
		$pattern = '/\sclass\s*=\s*(["\'])(?:(?:(?!\1).)*\s)?vkbm-reservation-block(?:\s(?:(?!\1).)*)?\1/is';
		if ( 0 !== preg_match( $pattern, $content ) ) {
			return $content;
		}

		$processor = new WP_HTML_Tag_Processor( $content );
		$root      = 'core/cover' === $name ? 'wp-block-cover' : 'wp-block-group';
		while ( $processor->next_tag() ) {
			if ( ! $processor->has_class( $root ) ) {
				continue;
			}
			foreach ( $hidden as $view ) {
				$processor->add_class( 'vkbm-hide-view-' . $view );
			}
			return $processor->get_updated_html();
		}

		return $content;
	}

	/**
	 * 本文に予約ブロックがある個別ページだけでスタイルを head に読み込む。
	 *
	 * @return void
	 */
	public function enqueue_view_styles(): void {
		$post = get_post();
		if ( ! is_singular() || ! $post || ! has_block( 'vk-booking-manager/reservation', $post ) ) {
			return;
		}

		wp_enqueue_style( generate_block_asset_handle( 'vk-booking-manager/reservation', 'style', 2 ) );
	}
}
