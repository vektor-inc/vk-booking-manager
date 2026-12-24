<?php
/**
 * Menu_Loop_Block::render_menu_selection_list() のスタッフ絞り込みテスト（#429）。
 *
 * issue #429「スタッフを選択しただけでも絞り込まれるようにしたい」への対応で、
 * 絞り込み検索でスタッフが選択されている（$staff_id > 0）とき、サービスメニュー一覧を
 * 「そのスタッフで予約できるメニュー」だけに絞り込む Menu_Loop_Block::render_menu_selection_list()
 * の判定基準（Menu_Loop_Block::is_menu_visible_for_staff_filter()）を検証する。
 *
 * 判定基準（issue #429 decision-record）:
 * - メニューの対応スタッフ（_vkbm_staff_ids）にそのスタッフが含まれる => 表示する
 * - 対応スタッフが未登録（空）のメニュー => 表示しない（スタッフ選択の有無に関わらず。#1144）
 *   （Availability_Service::resolve_staff_ids() が対応スタッフ未設定のメニューを
 *   指名の有無に関わらず受け付けない仕様と一致させるため）
 * - メニュー単位で指名無効（_vkbm_disable_nomination）のメニュー => スタッフ選択中は非表示にする
 * - スタッフ機能自体が無効（無料版、または基本設定でOFF）のとき => staff パラメータを無視し、
 *   絞り込みを行わない（安全側のフォールバック）
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Frontend;

use VKBookingManager\Admin\Pro_Upsell;
use VKBookingManager\Blocks\Menu_Loop_Block;
use VKBookingManager\PostTypes\Resource_Post_Type;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\Staff\Staff_Editor;
use WP_UnitTestCase;

/**
 * render_menu_selection_list() のスタッフ絞り込みを検証するテストクラス。
 *
 * @group blocks
 * @group staff
 */
class Menu_Loop_Selection_List_Staff_Filter_Test extends WP_UnitTestCase {

	/**
	 * テスト対象のブロックインスタンス。
	 *
	 * @var Menu_Loop_Block
	 */
	private $block;

	/**
	 * テスト前の全体設定（option）を退避する。
	 *
	 * @var mixed
	 */
	private $original_settings = false;

	/**
	 * 各テスト前にブロックインスタンスを用意し、全体設定を退避する。
	 */
	public function set_up(): void {
		parent::set_up();
		$this->block             = new Menu_Loop_Block();
		$this->original_settings = get_option( Settings_Repository::OPTION_KEY, false );
	}

	/**
	 * 全体設定・静的キャッシュをテスト前の状態へ戻す。
	 */
	public function tear_down(): void {
		if ( false === $this->original_settings ) {
			delete_option( Settings_Repository::OPTION_KEY );
		} else {
			update_option( Settings_Repository::OPTION_KEY, $this->original_settings );
		}
		Staff_Editor::clear_nomination_enabled_cache();
		parent::tear_down();
	}

	/**
	 * サイト全体の指名機能スイッチ（staff_enabled）を更新する。
	 *
	 * @param bool $enabled 指名機能を有効にする場合は true。
	 */
	private function set_site_wide_nomination( bool $enabled ): void {
		$repository                = new Settings_Repository();
		$settings                  = $repository->get_settings();
		$settings['staff_enabled'] = $enabled;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		Staff_Editor::clear_nomination_enabled_cache();
	}

	/**
	 * テスト用のサービスメニューを作成するヘルパー。
	 *
	 * @param string     $title               メニュータイトル（一覧HTML内での検出に使う）。
	 * @param array<int> $staff_ids           対応スタッフID配列（空配列は「対応スタッフ未登録」）。
	 * @param bool|null  $disable_nomination  true でこのメニューの指名を無効化。null はメタ未設定（既定＝指名を使う）。
	 * @return int 作成したサービスメニューの投稿ID。
	 */
	private function create_menu( string $title, array $staff_ids = array(), ?bool $disable_nomination = null ): int {
		$menu_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Service_Menu_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);

		if ( ! empty( $staff_ids ) ) {
			update_post_meta( $menu_id, '_vkbm_staff_ids', $staff_ids );
		}

		if ( null !== $disable_nomination ) {
			update_post_meta( $menu_id, '_vkbm_disable_nomination', $disable_nomination );
		}

		return $menu_id;
	}

	/** BM 設定で戻した終了済みメニューにもスタッフの条件を適用する。 */
	public function test_ended_menu_respects_staff_filter(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( '指名機能は Pro 版限定。' );
		}
		$this->set_site_wide_nomination( true );
		$staff = (int) $this->factory()->post->create( array( 'post_type' => Resource_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$other = (int) $this->factory()->post->create( array( 'post_type' => Resource_Post_Type::POST_TYPE, 'post_status' => 'publish' ) );
		$matches  = $this->create_menu( '対象の終了済み', array( $staff ) );
		$excluded = $this->create_menu( '対象外の終了済み', array( $other ) );
		foreach ( array( $matches, $excluded ) as $menu_id ) {
			update_post_meta( $menu_id, '_vkbm_service_period_end', ( new \DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d' ) );
			update_post_meta( $menu_id, '_vkbm_keep_ended_in_list', '1' );
		}
		$settings = ( new Settings_Repository() )->get_settings();
		$settings['reservation_show_ended_menus'] = true;
		update_option( Settings_Repository::OPTION_KEY, $settings );
		$this->block = new Menu_Loop_Block();
		$html = $this->block->get_selection_list( $staff )['html'];
		$this->assertStringContainsString( '対象の終了済み', $html );
		$this->assertStringNotContainsString( '対象外の終了済み', $html );
	}

	/**
	 * render_menu_selection_list( $staff_id ) が、スタッフ絞り込みの各条件を
	 * 正しく組み合わせて一覧の表示・非表示を判定することを検証する。
	 *
	 * Free版では Staff_Editor::is_nomination_enabled() が常に false のため、
	 * サイト全体の設定に関わらずスタッフ絞り込みは常に無効（全メニュー表示）になる。
	 * そのため期待値は Pro/Free 版で分岐させる。
	 */
	public function test_render_menu_selection_list_filters_by_staff(): void {
		$is_free = Pro_Upsell::is_free_edition();

		// 対応スタッフ（担当できる公開中のスタッフがいないメニューは一覧に出ない（#1144）ため、実在する公開中のスタッフを使う）。
		$target_staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$other_staff_id  = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		// 対応スタッフに指定スタッフを含むメニュー（指名は使う）。
		$menu_assigned = $this->create_menu( 'メニューA（対応スタッフに含む）', array( $target_staff_id ) );
		// 対応スタッフが別スタッフのみのメニュー（指名は使う）。
		$menu_other = $this->create_menu( 'メニューB（対応スタッフが別）', array( $other_staff_id ) );
		// 対応スタッフ未登録のメニュー（指名は使う）。
		$menu_unset = $this->create_menu( 'メニューC（対応スタッフ未登録）', array() );
		// 対応スタッフに指定スタッフを含むが、メニュー単位で指名を無効化しているメニュー。
		$menu_disabled = $this->create_menu( 'メニューD（指名無効）', array( $target_staff_id ), true );
		// 「指名無効」かつ「対応スタッフ未登録」の組み合わせ。担当できるスタッフがいないため、
		// 指名の設定に関わらず一覧に出ない（#1144）。
		$menu_disabled_unassigned = $this->create_menu( 'メニューF（指名無効・対応スタッフ未登録）', array(), true );

		$test_cases = array(
			array(
				'test_condition_name' => 'サイト全体ONかつ staff_id=0（指名なし）の場合 => スタッフの絞り込みは行わず、担当のいないメニューだけ外す（Free版は全件表示）',
				'site_wide'           => true,
				'staff_id'            => 0,
				'expected_visible'    => $is_free
					? array( $menu_assigned, $menu_other, $menu_unset, $menu_disabled, $menu_disabled_unassigned )
					: array( $menu_assigned, $menu_other, $menu_disabled ),
				'expected_hidden'     => $is_free
					? array()
					: array( $menu_unset, $menu_disabled_unassigned ),
			),
			array(
				'test_condition_name' => 'サイト全体ONかつ staff_id=対象スタッフの場合 => 対応スタッフに含むメニューのみ表示（Free版は絞り込み自体が無効なため全件表示）',
				'site_wide'           => true,
				'staff_id'            => $target_staff_id,
				'expected_visible'    => $is_free
					? array( $menu_assigned, $menu_other, $menu_unset, $menu_disabled, $menu_disabled_unassigned )
					: array( $menu_assigned ),
				'expected_hidden'     => $is_free
					? array()
					: array( $menu_other, $menu_unset, $menu_disabled, $menu_disabled_unassigned ),
			),
			array(
				'test_condition_name' => 'サイト全体OFF（スタッフ機能オフ）の場合 => staff_id が指定されていてもスタッフの絞り込みは無視し、担当のいないメニューだけ外す（Free版は全件表示）',
				'site_wide'           => false,
				'staff_id'            => $target_staff_id,
				'expected_visible'    => $is_free
					? array( $menu_assigned, $menu_other, $menu_unset, $menu_disabled, $menu_disabled_unassigned )
					: array( $menu_assigned, $menu_other, $menu_disabled ),
				'expected_hidden'     => $is_free
					? array()
					: array( $menu_unset, $menu_disabled_unassigned ),
			),
		);

		foreach ( $test_cases as $case ) {
			$this->set_site_wide_nomination( $case['site_wide'] );

			$output = $this->block->render_menu_selection_list( $case['staff_id'] );

			foreach ( $case['expected_visible'] as $menu_id ) {
				$this->assertStringContainsString(
					get_the_title( $menu_id ),
					$output,
					$case['test_condition_name'] . '（表示されるべきメニュー: ' . get_the_title( $menu_id ) . '）'
				);
			}

			foreach ( $case['expected_hidden'] as $menu_id ) {
				$this->assertStringNotContainsString(
					get_the_title( $menu_id ),
					$output,
					$case['test_condition_name'] . '（非表示になるべきメニュー: ' . get_the_title( $menu_id ) . '）'
				);
			}
		}
	}

	/**
	 * 絞り込んだ結果0件になる場合、render_menu_selection_list() が空文字を返すことを確認する（境界値）。
	 *
	 * app.js 側はこの空文字を「表示するメニューが無い」の判定に使うため、
	 * 絞り込み後に該当メニューが1件も無くなったケースでも同じ扱いになることを固定する。
	 */
	public function test_render_menu_selection_list_returns_empty_string_when_no_menu_matches_staff_filter(): void {
		if ( Pro_Upsell::is_free_edition() ) {
			$this->markTestSkipped( 'Free版ではスタッフ絞り込み自体が働かないため、0件になるケースは成立しない。' );
		}

		$this->set_site_wide_nomination( true );

		// 担当できる公開中のスタッフがいないメニューは一覧に出ない（#1144）ため、スタッフ絞り込みで
		// 0件になったことを確かめられるよう、実在する公開中のスタッフを使う。
		$target_staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$other_staff_id  = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		Service_Menu_Post_Type::clear_published_resource_ids_cache();

		// 対象スタッフが対応スタッフに含まれないメニューのみを用意する。
		$menu_title = 'メニューE（対応スタッフが別）';
		$this->create_menu( $menu_title, array( $other_staff_id ) );

		// 対照: スタッフを選ばなければ、同じメニューは一覧に出る（担当のいないメニューとして外れていない）。
		$this->assertStringContainsString( $menu_title, $this->block->render_menu_selection_list( 0 ) );

		// 対象スタッフで絞り込むと、表示するメニューが無くなり空文字になる。
		$this->assertSame( '', $this->block->render_menu_selection_list( $target_staff_id ) );
	}

	/**
	 * 「すべてのリソースが担当できる」（_vkbm_staff_all、#485）のメニューが、個別チェックの無い
	 * 公開中スタッフで絞り込んでも一覧に表示されることを検証する。
	 *
	 * 「すべて」は公開中のリソースへ展開されるため、下書き（非公開）のスタッフで絞り込んだ場合は表示しない。
	 * Free版では「すべて」フラグ自体を無視し、かつスタッフ絞り込みも働かないため全件表示になる。
	 */
	public function test_render_menu_selection_list_shows_all_staff_menu(): void {
		$is_free = Pro_Upsell::is_free_edition();
		$this->set_site_wide_nomination( true );
		Service_Menu_Post_Type::clear_published_resource_ids_cache();

		// 「すべて」の展開先になる公開中スタッフと、候補に含まれない下書きスタッフを実際に作る。
		$published_staff_id = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => '公開スタッフ',
			)
		);
		$draft_staff_id     = (int) $this->factory()->post->create(
			array(
				'post_type'   => Resource_Post_Type::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => '下書きスタッフ',
			)
		);

		// 「すべて」かつ個別チェックなし（指名は使う）。
		$menu_all = $this->create_menu( 'メニューG（すべてのスタッフが担当できる）', array() );
		update_post_meta( $menu_all, Service_Menu_Post_Type::META_STAFF_ALL, true );
		// 「選ぶ」かつ別スタッフのみ（比較用）。
		$menu_other = $this->create_menu( 'メニューH（対応スタッフが別）', array( 9201 ) );

		$test_cases = array(
			array(
				'test_condition_name' => '「すべて」のメニューは、個別チェックの無い公開中スタッフで絞り込んでも表示される（Free版は絞り込み自体が無効なため全件表示）',
				'staff_id'            => $published_staff_id,
				'expected_visible'    => $is_free ? array( $menu_all, $menu_other ) : array( $menu_all ),
				'expected_hidden'     => $is_free ? array() : array( $menu_other ),
			),
			array(
				'test_condition_name' => '「すべて」のメニューでも、下書き（非公開）スタッフで絞り込むと表示されない（Free版は全件表示）',
				'staff_id'            => $draft_staff_id,
				'expected_visible'    => $is_free ? array( $menu_all, $menu_other ) : array(),
				'expected_hidden'     => $is_free ? array() : array( $menu_all, $menu_other ),
			),
		);

		foreach ( $test_cases as $case ) {
			$output = $this->block->render_menu_selection_list( $case['staff_id'] );

			foreach ( $case['expected_visible'] as $menu_id ) {
				$this->assertStringContainsString(
					get_the_title( $menu_id ),
					$output,
					$case['test_condition_name'] . '（表示されるべきメニュー: ' . get_the_title( $menu_id ) . '）'
				);
			}

			foreach ( $case['expected_hidden'] as $menu_id ) {
				$this->assertStringNotContainsString(
					get_the_title( $menu_id ),
					$output,
					$case['test_condition_name'] . '（非表示になるべきメニュー: ' . get_the_title( $menu_id ) . '）'
				);
			}
		}
	}
}
