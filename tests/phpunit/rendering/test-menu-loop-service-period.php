<?php
/**
 * メニューループ（カード・一覧）の提供期間の表示と、終了済みメニューの除外のテスト（#972）。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Frontend;

use DateTimeImmutable;
use VKBookingManager\Blocks\Menu_Loop_Block;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use WP_UnitTestCase;

/**
 * 提供期間のカード表示と、終了済みメニューの一覧からの除外を検証するテスト。
 *
 * @group blocks
 * @group service-period
 */
class Menu_Loop_Service_Period_Test extends WP_UnitTestCase {

	/**
	 * テスト対象のブロックインスタンス。
	 *
	 * @var Menu_Loop_Block
	 */
	private $block;

	/**
	 * テスト前の日付書式。
	 *
	 * @var mixed
	 */
	private $original_date_format;

	/**
	 * テスト前の timezone_string。
	 *
	 * @var string
	 */
	private $original_timezone_string = '';

	/**
	 * ブロックと日付書式・タイムゾーンを用意する。
	 */
	public function set_up(): void {
		parent::set_up();
		$this->block                    = new Menu_Loop_Block();
		$this->original_date_format     = get_option( 'date_format' );
		$this->original_timezone_string = (string) get_option( 'timezone_string', '' );
		update_option( 'date_format', 'Y年n月j日' );
		update_option( 'timezone_string', 'Asia/Tokyo' );
		// 担当できるスタッフがいないメニューは一覧に出ない（#1144）ため、「すべて」で担当できる公開中のスタッフを用意する。
		$this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * 日付書式・タイムゾーンを元に戻す。
	 */
	public function tear_down(): void {
		update_option( 'date_format', $this->original_date_format );
		update_option( 'timezone_string', $this->original_timezone_string );
		parent::tear_down();
	}

	/**
	 * 今日から指定日数後の日付（サイトのタイムゾーン）を返す。
	 *
	 * @param int $days 日数。
	 * @return string Y-m-d。
	 */
	private function date_after( int $days ): string {
		return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * 提供期間を設定したメニューを作る。
	 *
	 * @param string $title タイトル。
	 * @param string $start 開始日（空は設定しない）。
	 * @param string $end   終了日（空は設定しない）。
	 * @return int メニューの投稿 ID。
	 */
	private function create_menu( string $title, string $start = '', string $end = '' ): int {
		$menu_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		// 基本料金を設定しておく（カード自体が空にならないようにするため）。
		update_post_meta( $menu_id, '_vkbm_base_price', 5000 );
		update_post_meta( $menu_id, Service_Menu_Post_Type::META_STAFF_ALL, '1' );
		if ( '' !== $start ) {
			update_post_meta( $menu_id, Service_Period::META_START, $start );
		}
		if ( '' !== $end ) {
			update_post_meta( $menu_id, Service_Period::META_END, $end );
		}

		return $menu_id;
	}

	/**
	 * カード: 提供期間があるときだけ「提供期間」の1行を、サイトの日付書式で出す。
	 */
	public function test_render_menu_card(): void {
		$label = __( 'Service period', 'vk-booking-manager' );

		$test_cases = array(
			array(
				'test_condition_name' => '開始日と終了日 => 「提供期間」の行に両方の日付が出る',
				'start'               => '2027-07-20',
				'end'                 => '2027-08-31',
				/* translators: 1: service period start date, 2: service period end date. */
				'expected_text'       => sprintf( _x( '%1$s - %2$s', 'service period range', 'vk-booking-manager' ), '<span class="vkbm-service-period__date">2027年7月20日</span>', '<span class="vkbm-service-period__date">2027年8月31日</span>' ),
			),
			array(
				'test_condition_name' => '開始日のみ => 「◯◯から」',
				'start'               => '2027-07-20',
				'end'                 => '',
				/* translators: %s: service period start date. */
				'expected_text'       => $this->expected_one_sided( __( 'From %s', 'vk-booking-manager' ), '<span class="vkbm-service-period__date">2027年7月20日</span>' ),
			),
			array(
				'test_condition_name' => '終了日のみ => 「◯◯まで」',
				'start'               => '',
				'end'                 => '2027-08-31',
				/* translators: %s: service period end date. */
				'expected_text'       => $this->expected_one_sided( __( 'Until %s', 'vk-booking-manager' ), '<span class="vkbm-service-period__date">2027年8月31日</span>' ),
			),
			array(
				'test_condition_name' => '期間なし => 行を出さない',
				'start'               => '',
				'end'                 => '',
				'expected_text'       => '',
			),
		);

		foreach ( $test_cases as $case ) {
			$menu_id = $this->create_menu( 'テストサービス', $case['start'], $case['end'] );
			$html    = $this->block->render_menu_card( $menu_id );

			if ( '' === $case['expected_text'] ) {
				$this->assertStringNotContainsString( '<dt>' . $label . '</dt>', $html, $case['test_condition_name'] );
				continue;
			}
			$this->assertStringContainsString( '<dt>' . $label . '</dt><dd>' . $case['expected_text'] . '</dd>', $html, $case['test_condition_name'] );
		}
	}

	/**
	 * 期待値用: 翻訳文言（%s を含む）のうち、日付以外の文字の部分を .vkbm-service-period__text の要素で包む。
	 *
	 * @param string $template 翻訳された文言（%s が日付の位置）。
	 * @param string $date_html 日付の要素の HTML。
	 * @return string 期待する HTML。
	 */
	private function expected_one_sided( string $template, string $date_html ): string {
		$wrap_text = static function ( string $text ): string {
			return (string) preg_replace( '/^(\s*)(.+?)(\s*)$/us', '$1<span class="vkbm-service-period__text">$2</span>$3', $text );
		};
		$parts     = explode( '%s', $template, 2 );
		return ( '' === $parts[0] ? '' : $wrap_text( $parts[0] ) ) . $date_html . ( '' === $parts[1] ? '' : $wrap_text( $parts[1] ) );
	}

	/**
	 * 予約ページのメニュー一覧: 終了済み（終了日 < 今日）だけが除外され、終了日が今日・開始前・期間なしは残る。
	 */
	public function test_selection_list_excludes_ended_menus(): void {
		$no_period  = $this->create_menu( '期間なし' );
		$ends_today = $this->create_menu( '終了日が今日', '', $this->date_after( 0 ) );
		$ongoing    = $this->create_menu( '期間中', $this->date_after( -10 ), $this->date_after( 10 ) );
		$upcoming   = $this->create_menu( '開始前', $this->date_after( 10 ), $this->date_after( 20 ) );
		$ended      = $this->create_menu( '終了済み', $this->date_after( -20 ), $this->date_after( -1 ) );

		$result = $this->block->get_selection_list( 0, array(), '', false );
		$ids    = $result['menu_ids'];

		foreach ( array( $no_period, $ends_today, $ongoing, $upcoming ) as $menu_id ) {
			$this->assertContains( $menu_id, $ids, get_the_title( $menu_id ) . ' は一覧に残る' );
		}
		$this->assertNotContains( $ended, $ids, '終了済みは一覧から外れる' );
	}

	/**
	 * メニューループ（ブロック）: 終了済みを出さず、それ以外は出す。
	 */
	public function test_loop_block_excludes_ended_menus(): void {
		$ongoing = $this->create_menu( '期間中のメニュー', $this->date_after( -10 ), $this->date_after( 10 ) );
		$ended   = $this->create_menu( '終了済みのメニュー', $this->date_after( -20 ), $this->date_after( -1 ) );

		$html = $this->block->render_block( array( 'loopId' => 'service-period-test' ) );

		$this->assertStringContainsString( 'data-menu-id="' . $ongoing . '"', $html, '期間中は出る' );
		$this->assertStringNotContainsString( 'data-menu-id="' . $ended . '"', $html, '終了済みは出ない' );
	}

	/** 既定オフで全件終了すると、表示形式とグループ設定にかかわらず空表示になる。 */
	public function test_loop_block_default_off_empty_across_display_modes(): void {
		$ended = $this->create_menu( '終了のみ', $this->date_after( -10 ), $this->date_after( -1 ) );
		$term  = wp_insert_term( '終了グループ', Service_Menu_Post_Type::TAXONOMY_GROUP );
		$this->assertIsArray( $term );
		wp_set_post_terms( $ended, array( (int) $term['term_id'] ), Service_Menu_Post_Type::TAXONOMY_GROUP );
		foreach ( array( 'card', 'text' ) as $display_mode ) {
			foreach ( array( true, false ) as $show_group ) {
				$html = $this->block->render_block(
					array(
						'loopId'            => 'ended-empty-test',
						'displayMode'       => $display_mode,
						'showGroupHeadings' => $show_group,
						'emptyMessage'      => '該当メニューなし',
					)
				);
				$this->assertStringContainsString( '該当メニューなし', $html );
				$this->assertStringNotContainsString( '終了のみ', $html );
				$this->assertStringNotContainsString( '終了グループ', $html );
			}
		}
	}

	/** 単体カードはメタ無しの終了済みでも従来の予約リンクを維持する。 */
	public function test_render_menu_card_without_keep_setting_preserves_link(): void {
		$ended = $this->create_menu( '従来カード', $this->date_after( -10 ), $this->date_after( -1 ) );
		$html  = $this->block->render_menu_card( $ended, array( 'showReserveButton' => true ) );
		$this->assertStringContainsString( '<a ', $html );
		$this->assertStringNotContainsString( 'is-ended', $html );
		$this->assertStringNotContainsString( 'vkbm-reservation-ended', $html );
		update_post_meta( $ended, '_vkbm_keep_ended_in_list', '0' );
		$this->assertSame( $html, $this->block->render_menu_card( $ended, array( 'showReserveButton' => true ) ) );
	}

	/** 終了前の各期間で、表示継続メタの有無がカードと一覧の HTML を変えない。 */
	public function test_keep_setting_preserves_active_menu_markup(): void {
		$test_cases = array(
			'無期限'         => array( '', '' ),
			'期間中'         => array( $this->date_after( -1 ), $this->date_after( 1 ) ),
			'開始前'         => array( $this->date_after( 1 ), $this->date_after( 2 ) ),
			'終了日が今日'   => array( '', $this->date_after( 0 ) ),
		);
		foreach ( $test_cases as $name => $period ) {
			$menu_id = $this->create_menu( $name . 'の HTML 比較', $period[0], $period[1] );
			foreach ( array( 'card', 'text' ) as $display_mode ) {
				$attributes = array(
					'loopId'            => 'keep-setting-markup-test',
					'displayMode'       => $display_mode,
					'showReserveButton' => true,
				);
				$card_before = $this->block->render_menu_card( $menu_id, $attributes );
				$loop_before = $this->block->render_block( $attributes );
				update_post_meta( $menu_id, '_vkbm_keep_ended_in_list', '1' );
				$this->assertSame( $card_before, $this->block->render_menu_card( $menu_id, $attributes ), $name . ' の単体表示 (' . $display_mode . ')' );
				$this->assertSame( $loop_before, $this->block->render_block( $attributes ), $name . ' の一覧表示 (' . $display_mode . ')' );
				delete_post_meta( $menu_id, '_vkbm_keep_ended_in_list' );
			}
		}
	}

	/** 一覧ブロックだけに終了済みの保存メニューを戻し、予約ページ選択一覧には漏らさない。 */
	public function test_kept_ended_menu_appears_only_in_public_loop(): void {
		$ended = $this->create_menu( '残す終了メニュー', $this->date_after( -10 ), $this->date_after( -1 ) );
		update_post_meta( $ended, '_vkbm_keep_ended_in_list', '1' );
		foreach ( array( 'card', 'text' ) as $display_mode ) {
			foreach ( array( true, false ) as $show_group ) {
				$html = $this->block->render_block(
					array(
						'loopId'            => 'kept-ended-test',
						'displayMode'       => $display_mode,
						'showMeta'          => true,
						'showGroupHeadings' => $show_group,
						'showReserveButton' => true,
					)
				);
				$this->assertStringContainsString( 'data-menu-id="' . $ended . '"', $html );
				$this->assertStringContainsString( __( 'Reservations have ended', 'vk-booking-manager' ), $html );
				$this->assertStringNotContainsString( 'href="' . home_url( '/booking/?menu_id=' . $ended ), $html );
			}
		}
		$this->assertNotContains( $ended, $this->block->get_selection_list( 0, array(), '', false )['menu_ids'] );
	}

	/** BM 設定の既定オフとオンで、表示だけを切り替え、予約フォームの ID は維持する。 */
	public function test_reservation_list_keeps_only_opted_in_ended_menu_without_selecting_it(): void {
		$active = $this->create_menu( '予約可能', $this->date_after( -1 ), $this->date_after( 1 ) );
		$ended  = $this->create_menu( '終了後も表示', $this->date_after( -5 ), $this->date_after( -1 ) );
		$hidden = $this->create_menu( '終了後は非表示', $this->date_after( -5 ), $this->date_after( -1 ) );
		wp_update_post( array( 'ID' => $active, 'menu_order' => 2 ) );
		wp_update_post( array( 'ID' => $ended, 'menu_order' => 1 ) );
		update_post_meta( $ended, '_vkbm_keep_ended_in_list', '1' );
		update_post_meta( $ended, '_vkbm_use_detail_page', '1' );
		$before = $this->block->get_selection_list();
		$this->assertStringNotContainsString( '終了後も表示', $before['html'] );
		$this->assertSame( array( $active ), $before['menu_ids'] );
		$off_settings = get_option( 'vkbm_provider_settings', array() );
		$off_settings['reservation_show_ended_menus'] = false;
		update_option( 'vkbm_provider_settings', $off_settings );
		$this->block = new Menu_Loop_Block();
		$this->assertSame( $before, $this->block->get_selection_list() );

		$settings = get_option( 'vkbm_provider_settings', array() );
		$settings['reservation_show_ended_menus'] = true;
		update_option( 'vkbm_provider_settings', $settings );
		$this->block = new Menu_Loop_Block();
		$after = $this->block->get_selection_list();
		$this->assertStringContainsString( '終了後も表示', $after['html'] );
		$this->assertStringContainsString( 'vkbm-reservation-ended', $after['html'] );
		$this->assertStringContainsString( get_permalink( $ended ), $after['html'] );
		$this->assertLessThan( strpos( $after['html'], '予約可能' ), strpos( $after['html'], '終了後も表示' ) );
		$this->assertStringNotContainsString( '終了後は非表示', $after['html'] );
		$this->assertStringNotContainsString( 'href="' . home_url( '/booking/?menu_id=' . $ended ), $after['html'] );
		$this->assertSame( $before['menu_ids'], $after['menu_ids'] );
		$this->assertStringNotContainsString( '終了後も表示', $this->block->get_selection_list( 0, array(), $this->date_after( 0 ) )['html'] );
		$this->assertNotContains( $hidden, $after['menu_ids'] );
		$settings['menu_loop_ended_label'] = '受付終了です';
		update_option( 'vkbm_provider_settings', $settings );
		$this->block = new Menu_Loop_Block();
		$this->assertStringContainsString( '受付終了です', $this->block->get_selection_list()['html'] );
	}

	/** 終了済みだけが対象でもカードを描画し、選択肢は空のままにする。 */
	public function test_reservation_list_with_only_ended_menu_has_html_and_no_menu_ids(): void {
		$ended = $this->create_menu( '終了済みだけ', $this->date_after( -5 ), $this->date_after( -1 ) );
		update_post_meta( $ended, '_vkbm_keep_ended_in_list', '1' );
		$settings = get_option( 'vkbm_provider_settings', array() );
		$settings['reservation_show_ended_menus'] = true;
		update_option( 'vkbm_provider_settings', $settings );
		$this->block = new Menu_Loop_Block();
		$result = $this->block->get_selection_list();
		$this->assertStringContainsString( '終了済みだけ', $result['html'] );
		$this->assertSame( array(), $result['menu_ids'] );
	}
	/** 1日のみは開催日を曜日付きで表示する。 */
	public function test_render_menu_card_single_day(): void {
		$menu_id = $this->create_menu( 'セミナー', '2027-12-05', '2027-12-05' );
		update_post_meta( $menu_id, Service_Period::META_MODE, 'single' );
		$html = $this->block->render_menu_card( $menu_id );
		$this->assertStringContainsString( '<dt>' . esc_html__( 'Event date', 'vk-booking-manager' ) . '</dt>', $html );
		$this->assertStringContainsString( '<span class="vkbm-service-period__date">' . esc_html( Service_Period::format_single_date( '2027-12-05' ) ) . '</span>', $html );

		// メタを直接変更した場合も、日付が無効なら開催日の行を出さない。
		foreach ( array( '', '2027-02-30' ) as $invalid_date ) {
			update_post_meta( $menu_id, Service_Period::META_START, $invalid_date );
			$html = $this->block->render_menu_card( $menu_id );
			$this->assertStringNotContainsString( '<dt>' . esc_html__( 'Event date', 'vk-booking-manager' ) . '</dt>', $html, '無効な開始日: ' . $invalid_date );
		}
	}

	/**
	 * issue #1083・#1352: 単日と期間の開催日・予約可能日を出し分ける。
	 */
	public function test_single_day_and_range_e2e_labels(): void {
		$test_cases = array(
			'1日のみは開催日と曜日を出し予約可能日を隠す' => array( 'mode' => 'single', 'event' => true ),
			'期間は提供期間と予約可能日を出し開催日を隠す' => array( 'mode' => 'range', 'event' => false ),
		);
		$previous_plugin_translations = isset( $GLOBALS['l10n']['vk-booking-manager'] ) ? clone $GLOBALS['l10n']['vk-booking-manager'] : null;
		$previous_wp_locale = $GLOBALS['wp_locale'];
		$previous_default_translations = isset( $GLOBALS['l10n']['default'] ) ? clone $GLOBALS['l10n']['default'] : null;
		$switched_locale = false;
		try {
			$switched_locale = switch_to_locale( 'ja' );
			// wp-env のテスト用コアは別配置のため、サイトに導入済みの翻訳を読む。
			$this->assertTrue( load_textdomain( 'default', dirname( __DIR__, 5 ) . '/languages/ja.mo', 'ja' ) );
			load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );
			$GLOBALS['wp_locale'] = new \WP_Locale();
			foreach ( $test_cases as $name => $case ) {
				$menu_id = $this->create_menu( '表示確認' );
				update_post_meta( $menu_id, Service_Period::META_MODE, $case['mode'] );
				update_post_meta( $menu_id, Service_Period::META_START, '2027-12-05' );
				update_post_meta( $menu_id, Service_Period::META_END, '2027-12-05' );
				update_post_meta( $menu_id, '_vkbm_reservation_day_type', 'weekday' );
				$html = $this->block->render_menu_card( $menu_id );
				if ( $case['event'] ) {
					$this->assertStringContainsString( '開催日', $html, $name );
					$this->assertStringContainsString( '2027年12月5日（日）', $html, $name );
					$this->assertStringNotContainsString( '提供期間', $html, $name );
					$this->assertStringNotContainsString( '予約可能日', $html, $name );
					$this->assertStringNotContainsString( '平日', $html, $name );

				} else {
					$this->assertStringNotContainsString( '開催日', $html, $name );
					$this->assertStringContainsString( '提供期間', $html, $name );
					$this->assertStringContainsString( '予約可能日', $html, $name );
					$this->assertStringContainsString( '平日', $html, $name );
				}
			}
		} finally {
			if ( $switched_locale ) {
				restore_previous_locale();
			}
			$GLOBALS['wp_locale'] = $previous_wp_locale;
			if ( null === $previous_plugin_translations ) {
				unset( $GLOBALS['l10n']['vk-booking-manager'] );
			} else {
				$GLOBALS['l10n']['vk-booking-manager'] = $previous_plugin_translations;
			}
			if ( null === $previous_default_translations ) {
				unset( $GLOBALS['l10n']['default'] );
			} else {
				$GLOBALS['l10n']['default'] = $previous_default_translations;
			}
		}
	}

}
