<?php
/**
 * 予約ボタン共通描画ヘルパーのユニットテスト。
 *
 * メニューループブロックと予約に進むボタンブロックで共有する
 * Reservation_Button_Renderer の挙動を検証する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Frontend;

use VKBookingManager\Blocks\Reservation_Button_Block;
use VKBookingManager\Blocks\Reservation_Button_Renderer;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/**
 * Reservation_Button_Renderer の挙動を保証するテスト。
 */
class Reservation_Button_Renderer_Test extends WP_UnitTestCase {
	/** 終了後の表示はリンク先が未設定でも出し、既定・独自文言と読み上げ名を検証する。 */
	public function test_kept_ended_menu_is_noninteractive_even_without_reservation_url(): void {
		$post = $this->create_menu_post(
			array(
				Service_Period::META_END   => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ),
				'_vkbm_keep_ended_in_list' => '1',
				'_vkbm_online_unavailable' => '1',
			)
		);
		$html = $this->make_renderer()->render_button( $post );
		$this->assertStringContainsString( __( 'Reservations have ended', 'vk-booking-manager' ), $html );
		$this->assertStringContainsString( __( 'Reservations have ended', 'vk-booking-manager' ) . '：Sample Plan', $html );
		$this->assertStringNotContainsString( '<a ', $html );
		$this->assertStringNotContainsString( 'href=', $html );
		$this->assertStringNotContainsString( 'Online reservation unavailable', $html );

		$this->set_settings( array( 'menu_loop_ended_label' => '受付終了' ) );
		$custom_html = $this->make_renderer()->render_button( $post );
		$this->assertStringContainsString( '受付終了', $custom_html );

		$this->set_settings( array( 'menu_loop_ended_label' => '   ' ) );
		$this->assertStringContainsString( __( 'Reservations have ended', 'vk-booking-manager' ), $this->make_renderer()->render_button( $post ) );
	}

	/** 終了案内は指定サイズだけを反映し、サイズ指定なしではカードの外形を維持する。 */
	public function test_render_button_kept_ended_menu_uses_allowed_size_classes(): void {
		$post = $this->create_menu_post(
			array(
				Service_Period::META_END   => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ),
				'_vkbm_keep_ended_in_list' => '1',
			)
		);
		$renderer = $this->make_renderer();
		$cases    = array(
			'省略'   => array( array(), 'vkbm-reservation-ended' ),
			'極小'   => array( array( 'size' => 'xs' ), 'vkbm-reservation-ended vkbm-button__xs' ),
			'小'     => array( array( 'size' => 'sm' ), 'vkbm-reservation-ended vkbm-button__sm' ),
			'大'     => array( array( 'size' => 'lg' ), 'vkbm-reservation-ended vkbm-button__lg' ),
			'想定外' => array( array( 'size' => 'evil-class' ), 'vkbm-reservation-ended' ),
		);

		foreach ( $cases as $name => $case ) {
			list( $args, $expected_class ) = $case;
			$html = $renderer->render_button( $post, $args );
			$this->assertStringContainsString( 'class="' . $expected_class . '"', $html, $name );
			$this->assertStringNotContainsString( 'evil-class', $html, $name );
			$this->assertStringNotContainsString( '<a ', $html, $name );
		}
	}

	/** 終了していなければ新メタの有無で既存 HTML は変わらない。 */
	public function test_keep_setting_does_not_change_active_menu_html(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$test_cases = array(
			'無期限'     => array(),
			'終了日が今日' => array( Service_Period::META_END => wp_date( 'Y-m-d' ) ),
			'期間中'     => array(
				Service_Period::META_START => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ),
				Service_Period::META_END   => ( new \DateTimeImmutable( 'tomorrow', wp_timezone() ) )->format( 'Y-m-d' ),
			),
			'開始前'     => array(
				Service_Period::META_START => ( new \DateTimeImmutable( 'tomorrow', wp_timezone() ) )->format( 'Y-m-d' ),
				Service_Period::META_END   => ( new \DateTimeImmutable( '+2 days', wp_timezone() ) )->format( 'Y-m-d' ),
			),
		);
		foreach ( $test_cases as $name => $period_meta ) {
			$post   = $this->create_menu_post( $period_meta );
			$before = $this->make_renderer()->render_button( $post );
			update_post_meta( $post->ID, '_vkbm_keep_ended_in_list', '1' );
			$this->assertSame( $before, $this->make_renderer()->render_button( $post ), $name );
		}
	}

	/** 終了済みで表示継続メタが無い場合、従来どおりの予約リンク HTML を返す。 */
	public function test_render_button_ended_without_keep_setting(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$post   = $this->create_menu_post( array( Service_Period::META_END => ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ) ) );
		$before = $this->make_renderer()->render_button( $post );
		$this->assertStringContainsString( 'menu_id=' . $post->ID, $before );
		$this->assertStringContainsString( '<a ', $before );
		update_post_meta( $post->ID, '_vkbm_keep_ended_in_list', '0' );
		$this->assertSame( $before, $this->make_renderer()->render_button( $post ) );
	}

	/**
	 * 各テスト後に基本設定オプションを掃除する。
	 */
	public function tear_down(): void {
		$_GET = array();
		delete_option( Settings_Repository::OPTION_KEY );
		parent::tear_down();
	}

	/**
	 * 指定した値で基本設定オプションを保存する。
	 *
	 * 既定値とマージされるため、必要なキーだけ渡せばよい。
	 *
	 * @param array<string,mixed> $settings 保存する設定値。
	 * @return void
	 */
	private function set_settings( array $settings ): void {
		update_option( Settings_Repository::OPTION_KEY, $settings );
	}

	/**
	 * 実リポジトリを使ったレンダラーを生成する。
	 *
	 * @return Reservation_Button_Renderer
	 */
	private function make_renderer(): Reservation_Button_Renderer {
		return new Reservation_Button_Renderer( new Settings_Repository() );
	}

	/**
	 * サービスメニュー投稿を1件作成する。
	 *
	 * @param array<string,mixed> $meta 付与するメタ。
	 * @return \WP_Post
	 */
	private function create_menu_post( array $meta = array() ): \WP_Post {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_title'  => 'Sample Plan',
				'post_status' => 'publish',
			)
		);

		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}

		return get_post( $post_id );
	}

	/**
	 * 予約ページが設定済みなら menu_id 付きのリンクHTMLを生成する。
	 */
	public function test_render_button_builds_link_with_menu_id(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button( $post );

		// アンカー要素で menu_id クエリ付きのリンクが出力されること。
		$this->assertStringContainsString( '<a ', $html );
		$this->assertStringContainsString( 'menu_id=' . $post->ID, $html );
		$this->assertStringContainsString( 'vkbm-button', $html );
	}

	/**
	 * サイズを省略した場合は標準サイズ（サイズクラス無し）になる。
	 */
	public function test_render_button_has_no_size_class_by_default(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reservation/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button( $post );

		$this->assertStringContainsString( 'class="vkbm-button"', $html );
		$this->assertDoesNotMatchRegularExpression( '/vkbm-button__/', $html );
	}

	/**
	 * 許可したサイズ値を指定すると、対応するサイズ修飾クラスが付く。
	 */
	public function test_render_button_adds_size_class_for_allowed_sizes(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reservation/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$expected = array(
			Reservation_Button_Renderer::SIZE_XS => 'vkbm-button vkbm-button__xs',
			Reservation_Button_Renderer::SIZE_SM => 'vkbm-button vkbm-button__sm',
			Reservation_Button_Renderer::SIZE_LG => 'vkbm-button vkbm-button__lg',
		);
		foreach ( $expected as $size => $class ) {
			$html = $renderer->render_button( $post, array( 'size' => $size ) );
			$this->assertStringContainsString( 'class="' . $class . '"', $html );
		}
	}

	/**
	 * 想定外のサイズ値は標準サイズ（サイズクラス無し）になり、任意の文字列は出力されない。
	 */
	public function test_render_button_ignores_unexpected_size(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reservation/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button( $post, array( 'size' => 'evil-class' ) );

		$this->assertStringContainsString( 'class="vkbm-button"', $html );
		$this->assertStringNotContainsString( 'evil-class', $html );
	}

	/**
	 * 予約ボタンブロックは従来どおり小さいサイズ（vkbm-button__sm）で出力する。
	 */
	public function test_reservation_button_block_keeps_small_size_class(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reservation/' ) ) );
		$post  = $this->create_menu_post();
		$block = new Reservation_Button_Block( $this->make_renderer() );

		// render_block() を直接呼ぶと、get_block_wrapper_attributes() が前提とする
		// 「描画中のブロック情報」（WP_Block_Supports::$block_to_render）が未設定のままになり
		// コア側で警告が出る。本番の描画時と同じ形で設定してから呼び、後で元に戻す。
		// do_blocks() 経由にしないのは、CI ではビルドを行わず build/ の block.json が無いため
		// ブロック型が登録されず出力が空になるため。ブロック型が未登録の場合、
		// コアは supports を適用せず空配列を返すだけなので警告にはならない。
		$previous_block_to_render = \WP_Block_Supports::$block_to_render;
		try {
			\WP_Block_Supports::$block_to_render = array(
				'blockName' => 'vk-booking-manager/reservation-button',
				'attrs'     => array( 'menuId' => $post->ID ),
			);

			$html = $block->render_block( array( 'menuId' => $post->ID ) );
		} finally {
			\WP_Block_Supports::$block_to_render = $previous_block_to_render;
		}

		$this->assertStringContainsString( 'vkbm-button vkbm-button__sm', $html );
	}

	/**
	 * オンライン予約不可のプランは無効状態の span を出力する。
	 */
	public function test_render_button_renders_disabled_span_for_unavailable_menu(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		$html = $renderer->render_button( $post );

		// 非活性ボタンは span 要素かつ aria-disabled を持つこと。
		$this->assertStringContainsString( '<span', $html );
		$this->assertStringContainsString( 'aria-disabled="true"', $html );
		$this->assertStringContainsString( 'is-disabled', $html );
		// 死にリンクにならないよう href は出力しないこと。
		$this->assertStringNotContainsString( '<a ', $html );
		// role="link" は aria-disabled と意味が衝突するため出力しないこと。
		$this->assertStringNotContainsString( 'role="link"', $html );
		// 可視ラベルが「ウェブ予約不可（Online reservation unavailable）」に
		// なっていること（issue #451: 独自ラベル未指定時）。
		// 英語文言を直書きせず、本番コードと同じ翻訳ルックアップから期待値を組み立てる
		// （翻訳が読み込まれるロケールでも落ちないようにする）。
		$expected_label = esc_html( __( 'Online reservation unavailable', 'vk-booking-manager' ) );
		$this->assertStringContainsString( $expected_label, $html );
		// 無効理由は title に残ること（ホバー時の補助）。
		$expected_reason = esc_attr( __( 'This menu does not accept online reservations.', 'vk-booking-manager' ) );
		$this->assertStringContainsString( 'title="' . $expected_reason . '"', $html );
	}

	/**
	 * オンライン予約不可のプランの無効理由（title）に「メニューの呼び方」を差し込む（#1129）。
	 *
	 * 空欄・「メニュー」なら今までどおりの文にする。期待値は翻訳の読み込み状態によらないよう、本番と同じ翻訳関数から組み立てる。
	 */
	public function test_render_button(): void {
		$default_reason = esc_attr( __( 'This menu does not accept online reservations.', 'vk-booking-manager' ) );
		/* translators: %s: menu label configured in settings. */
		$plan_reason    = esc_attr( sprintf( __( 'This %s does not accept online reservations.', 'vk-booking-manager' ), 'プラン' ) );

		$test_cases = array(
			array(
				'test_condition_name' => '呼び方が未保存の場合 => 今までどおりの無効理由',
				'settings'            => array(),
				'expected'            => 'title="' . $default_reason . '"',
			),
			array(
				'test_condition_name' => '呼び方に メニュー と入力した場合 => 今までどおりの無効理由',
				'settings'            => array( 'menu_label' => 'メニュー' ),
				'expected'            => 'title="' . $default_reason . '"',
			),
			array(
				'test_condition_name' => '呼び方が プラン の場合 => プラン を差し込んだ無効理由',
				'settings'            => array( 'menu_label' => 'プラン' ),
				'expected'            => 'title="' . $plan_reason . '"',
			),
		);

		$post = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		foreach ( $test_cases as $case ) {
			// 予約ページの URL と呼び方を保存してから描画する。
			$this->set_settings( array_merge( array( 'reservation_page_url' => home_url( '/reserve/' ) ), $case['settings'] ) );

			$html = $this->make_renderer()->render_button( $post );

			$this->assertStringContainsString( $case['expected'], $html, $case['test_condition_name'] );
		}
	}

	/**
	 * ブロック属性で独自ラベル（label 引数）が指定されていても、
	 * オンライン予約不可のメニューでは「ウェブ予約不可」の表示を優先する（issue #451）。
	 */
	public function test_render_button_prefers_disabled_label_over_custom_label_when_unavailable(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		// ブロック属性由来の独自ラベル（label 引数）を明示指定していても無視されること。
		$html = $renderer->render_button(
			$post,
			array(
				'label' => 'カスタム予約ラベル',
			)
		);

		$expected_label = esc_html( __( 'Online reservation unavailable', 'vk-booking-manager' ) );
		$this->assertStringContainsString( $expected_label, $html );
		$this->assertStringNotContainsString( 'カスタム予約ラベル', $html );
	}

	/**
	 * 基本設定の予約ボタンラベルのみを設定した場合も（label 引数は渡さず既定ラベル解決に
	 * 任せた場合も）、オンライン予約不可のメニューでは「ウェブ予約不可」の表示を優先する
	 * （issue #451・安藤さんレビュー指摘: 属性ラベルと同時に渡すケースだけでは
	 * 基本設定ラベル単独での優先を確認できていなかったため、ケースを分離）。
	 */
	public function test_render_button_prefers_disabled_label_over_settings_label_when_unavailable(): void {
		$this->set_settings(
			array(
				'reservation_page_url' => home_url( '/reserve/' ),
				Reservation_Button_Renderer::SETTING_RESERVE_LABEL => 'いますぐ予約',
			)
		);
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		// label 引数を渡さず、基本設定ラベルが既定ラベルとして解決される状態で呼ぶ。
		$html = $renderer->render_button( $post );

		// 基本設定ラベル（いますぐ予約）が出ないこと。
		$this->assertStringNotContainsString( 'いますぐ予約', $html );
		// 「ウェブ予約不可」（Online reservation unavailable）が出ること。
		$expected_label = esc_html( __( 'Online reservation unavailable', 'vk-booking-manager' ) );
		$this->assertStringContainsString( $expected_label, $html );
	}

	/**
	 * オンライン予約可能なメニューでは、従来どおり指定ラベル（基本設定・属性）を表示する。
	 */
	public function test_render_button_keeps_custom_label_when_available(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button(
			$post,
			array(
				'label' => 'カスタム予約ラベル',
			)
		);

		$this->assertStringContainsString( 'カスタム予約ラベル', $html );
		$disabled_label = esc_html( __( 'Online reservation unavailable', 'vk-booking-manager' ) );
		$this->assertStringNotContainsString( $disabled_label, $html );
	}

	/**
	 * 無効ボタンでもプラン名（accessible_suffix）が読み上げ用テキストに含まれる。
	 *
	 * 可視ラベルが「ウェブ予約不可」になったことで理由文の重複読み上げは無くなるが、
	 * どのプランのボタンかを伝えるためプラン名は screen-reader-text に残す（issue #451）。
	 */
	public function test_render_disabled_button_includes_plan_name_for_screen_readers(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		$html = $renderer->render_button(
			$post,
			array(
				'accessible_suffix' => 'Sample Plan',
			)
		);

		$this->assertStringContainsString( 'screen-reader-text', $html );
		$this->assertStringContainsString( 'Sample Plan', $html );
		// 理由文（disabled_reason）は screen-reader-text 内には重複して含めないこと。
		// title には残るため、html 全体からではなく screen-reader-text の中身だけを見て検証する。
		$this->assertMatchesRegularExpression(
			'/<span class="screen-reader-text"> Sample Plan<\/span>/',
			$html
		);
	}

	/**
	 * 予約ページ未設定かつ代替URLも無い場合は空文字を返す。
	 */
	public function test_render_button_returns_empty_when_no_url(): void {
		$this->set_settings( array( 'reservation_page_url' => '' ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button( $post );

		$this->assertSame( '', $html );
	}

	/**
	 * get_reservation_page_url() / render_button() が、自サイトのURLだけを使い、旧ドメインのURLは使わないことを検証する（issue #1049）。
	 */
	public function test_get_reservation_page_url(): void {
		$published_page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$trash_page_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'trash',
			)
		);

		$test_cases = array(
			array(
				'test_condition_name'  => '自サイトの絶対URL => そのまま使う',
				'reservation_page_url' => home_url( '/booking/' ),
				'expected'             => home_url( '/booking/' ),
				'expect_button'        => true,
			),
			array(
				'test_condition_name'  => '相対パス => 自サイトのURLにして使う',
				'reservation_page_url' => '/booking/',
				'expected'             => home_url( '/booking/' ),
				'expect_button'        => true,
			),
			array(
				'test_condition_name'  => 'http と https が違うだけの自サイトURL => 使う',
				'reservation_page_url' => 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/booking/',
				'expected'             => 'https://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/booking/',
				'expect_button'        => true,
			),
			array(
				'test_condition_name'  => '旧ドメインのURL => 使わない（ボタンも出さない）',
				'reservation_page_url' => 'https://old.example.com/booking/',
				'expected'             => '',
				'expect_button'        => false,
			),
			array(
				'test_condition_name'  => '公開中の固定ページを選択（URL は旧ドメインのまま） => ページのパーマリンクを使う（#1050）',
				'reservation_page_id'  => $published_page_id,
				'reservation_page_url' => 'https://old.example.com/booking/',
				'expected'             => get_permalink( $published_page_id ),
				'expect_button'        => true,
			),
			array(
				'test_condition_name'  => 'ゴミ箱の固定ページを選択（URL は自サイト） => 使わない（URL へフォールバックせずボタンも出さない）',
				'reservation_page_id'  => $trash_page_id,
				'reservation_page_url' => home_url( '/booking/' ),
				'expected'             => '',
				'expect_button'        => false,
			),
		);

		foreach ( $test_cases as $case ) {
			$this->set_settings(
				array(
					'reservation_page_id'  => $case['reservation_page_id'] ?? 0,
					'reservation_page_url' => $case['reservation_page_url'],
				)
			);
			$renderer = $this->make_renderer();

			$this->assertSame( $case['expected'], $renderer->get_reservation_page_url(), $case['test_condition_name'] );

			$html = $renderer->render_button( $this->create_menu_post() );
			$this->assertSame( $case['expect_button'], false !== strpos( $html, 'href=' ), $case['test_condition_name'] . '（ボタンのリンク出力）' ); // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- strpos の返り値が false でないことを比較する。
			$this->assertStringNotContainsString( 'old.example.com', $html, $case['test_condition_name'] . '（旧ドメインを出力しない）' );
		}
	}

	/**
	 * オンライン予約不可でも、予約ページ未設定かつ代替URLが無い場合は
	 * 無効ボタンを出さず空文字を返す（リンク解決を disabled 分岐より先に行う）。
	 */
	public function test_render_button_returns_empty_for_unavailable_menu_without_url(): void {
		$this->set_settings( array( 'reservation_page_url' => '' ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		// fallback_url を渡さなければ、無効ボタンも出さずに空文字を返すこと。
		$html = $renderer->render_button( $post );

		$this->assertSame( '', $html );
	}

	/**
	 * オンライン予約不可かつ fallback_url がある場合は、無効ボタンを出力する。
	 */
	public function test_render_button_renders_disabled_when_unavailable_with_fallback(): void {
		$this->set_settings( array( 'reservation_page_url' => '' ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post(
			array(
				Reservation_Button_Renderer::META_ONLINE_UNAVAILABLE => '1',
			)
		);

		$html = $renderer->render_button(
			$post,
			array(
				'fallback_url' => 'https://example.com/fallback/',
			)
		);

		// リンク先が解決できる場合はオンライン予約不可の無効ボタンを表示すること。
		$this->assertStringContainsString( 'aria-disabled="true"', $html );
		$this->assertStringContainsString( 'is-disabled', $html );
		$this->assertStringNotContainsString( '<a ', $html );
	}

	/**
	 * 予約ページ未設定でも fallback_url が指定されていればそれを使う。
	 */
	public function test_render_button_uses_fallback_url_when_page_unset(): void {
		$this->set_settings( array( 'reservation_page_url' => '' ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button(
			$post,
			array(
				'fallback_url' => 'https://example.com/fallback/',
			)
		);

		$this->assertStringContainsString( '<a ', $html );
		$this->assertStringContainsString( 'example.com/fallback', $html );
		// 予約ページ未設定なので menu_id は付かないこと。
		$this->assertStringNotContainsString( 'menu_id=', $html );
	}

	/**
	 * accessible_suffix を渡すと aria-label にプラン名等を含める。
	 */
	public function test_render_button_includes_accessible_name(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();

		$html = $renderer->render_button(
			$post,
			array(
				'accessible_suffix' => 'Sample Plan',
			)
		);

		$this->assertStringContainsString( 'aria-label="', $html );
		$this->assertStringContainsString( 'Sample Plan', $html );
	}

	/**
	 * ラベル未指定時は基本設定の予約ボタンラベルを既定として使う。
	 */
	public function test_get_default_reserve_label_uses_settings(): void {
		$this->set_settings(
			array(
				Reservation_Button_Renderer::SETTING_RESERVE_LABEL => 'いますぐ予約',
			)
		);
		$renderer = $this->make_renderer();

		$this->assertSame( 'いますぐ予約', $renderer->get_default_reserve_label() );
	}

	/**
	 * build_reservation_link() が、表示中の URL の検証済みの日付だけをリンクへ引き継ぐことを検証する。
	 */
	public function test_build_reservation_link_carries_valid_dates_only(): void {
		$this->set_settings( array( 'reservation_page_url' => home_url( '/reserve/' ) ) );
		$renderer = $this->make_renderer();
		$post     = $this->create_menu_post();
		$base     = home_url( '/reserve/' ) . '?menu_id=' . $post->ID;

		$test_cases = array(
			array(
				'test_condition_name' => 'date がある => 引き継ぐ',
				'get'                 => array( 'date' => '2098-10-20' ),
				'expected'            => $base . '&date=2098-10-20',
			),
			array(
				'test_condition_name' => '不正な date => 引き継がない',
				'get'                 => array( 'date' => '2098-02-31' ),
				'expected'            => $base,
			),
			array(
				'test_condition_name' => 'スクリプト混じりの値 => 引き継がない',
				'get'                 => array( 'date' => '"><script>alert(1)</script>' ),
				'expected'            => $base,
			),
			array(
				'test_condition_name' => 'クエリなし => 従来どおり menu_id だけ',
				'get'                 => array(),
				'expected'            => $base,
			),
		);

		foreach ( $test_cases as $case ) {
			$_GET = $case['get'];
			$this->assertSame( $case['expected'], $renderer->build_reservation_link( $post ), $case['test_condition_name'] );
		}
		$_GET = array();
	}
}
