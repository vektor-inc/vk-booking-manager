<?php
/**
 * 管理画面の呼び方の基本値・登録ラベルの回帰テスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\ProviderSettings;

use VKBookingManager\Bookings\Booking_Admin;
use VKBookingManager\Multilingual\Multilingual_Labels;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/**
 * 管理画面の呼び方を検証する。
 *
 * @group provider-settings
 * @group resource-labels
 */
class Admin_Menu_Label_Test extends WP_UnitTestCase {
	/**
	 * テスト前の翻訳テーブル。
	 *
	 * @var object|null
	 */
	private $saved_translations;

	/**
	 * テストの実行順に依存せず日本語の翻訳を読み込む。
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->saved_translations = $GLOBALS['l10n']['vk-booking-manager'] ?? null;
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo' );
	}

	/**
	 * テスト後に基本値・分類・投稿タイプの登録を戻す。
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Settings_Repository::OPTION_KEY );
		\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
		delete_option( Multilingual_Labels::OPTION_KEY );
		if ( null === $this->saved_translations ) {
			unload_textdomain( 'vk-booking-manager', true );
		} else {
			$GLOBALS['l10n']['vk-booking-manager'] = $this->saved_translations; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- テスト前の翻訳テーブルを復元する。
		}
		$this->register_labels();
		parent::tear_down();
	}

	/**
	 * 設定変更後に投稿タイプ・分類のラベルを登録し直す。
	 *
	 * @return array ラベル（投稿タイプ・タグ・グループ）。
	 */
	private function register_labels(): array {
		unregister_post_type( Service_Menu_Post_Type::POST_TYPE );
		unregister_taxonomy( Service_Menu_Post_Type::TAXONOMY );
		unregister_taxonomy( Service_Menu_Post_Type::TAXONOMY_GROUP );
		$post_type = new Service_Menu_Post_Type();
		$post_type->register_post_type();
		$post_type->register_taxonomy();

		return array(
			get_post_type_object( Service_Menu_Post_Type::POST_TYPE )->labels,
			get_taxonomy( Service_Menu_Post_Type::TAXONOMY )->labels,
			get_taxonomy( Service_Menu_Post_Type::TAXONOMY_GROUP )->labels,
		);
	}

	/**
	 * 未設定・既定値の全ラベルを従来の翻訳結果と照合する。
	 *
	 * @return void
	 */
	public function test_register_post_type_defaults(): void {
		$expected = array(
			array(
				'name'                  => __( 'Service Menu', 'vk-booking-manager' ),
				'singular_name'         => __( 'Service Menu', 'vk-booking-manager' ),
				'menu_name'             => __( 'BM Service', 'vk-booking-manager' ),
				'name_admin_bar'        => __( 'Service Menu', 'vk-booking-manager' ),
				'add_new'               => __( 'New addition', 'vk-booking-manager' ),
				'add_new_item'          => __( 'Add service', 'vk-booking-manager' ),
				'edit_item'             => __( 'Edit service menu', 'vk-booking-manager' ),
				'new_item'              => __( 'New service menu', 'vk-booking-manager' ),
				'view_item'             => __( 'Display service menu', 'vk-booking-manager' ),
				'search_items'          => __( 'Search service menu', 'vk-booking-manager' ),
				'not_found'             => __( 'Service menu not found.', 'vk-booking-manager' ),
				'not_found_in_trash'    => __( 'There is no service menu in the trash can.', 'vk-booking-manager' ),
				'all_items'             => __( 'All services', 'vk-booking-manager' ),
				'archives'              => __( 'Service menu archive', 'vk-booking-manager' ),
				'attributes'            => __( 'Service menu attributes', 'vk-booking-manager' ),
				'insert_into_item'      => __( 'Insert into service menu', 'vk-booking-manager' ),
				'uploaded_to_this_item' => __( 'Upload to this service menu', 'vk-booking-manager' ),
			),
			array(
				'name'              => __( 'Service Tag', 'vk-booking-manager' ),
				'singular_name'     => __( 'Service Tag', 'vk-booking-manager' ),
				'search_items'      => __( 'Find your service tag', 'vk-booking-manager' ),
				'all_items'         => __( 'All service tags', 'vk-booking-manager' ),
				'parent_item'       => __( 'Parent service tag', 'vk-booking-manager' ),
				'parent_item_colon' => __( 'Parent service tag:', 'vk-booking-manager' ),
				'edit_item'         => __( 'Edit service tag', 'vk-booking-manager' ),
				'update_item'       => __( 'Update service tag', 'vk-booking-manager' ),
				'add_new_item'      => __( 'Add service tag', 'vk-booking-manager' ),
				'new_item_name'     => __( 'New Service Tag Name', 'vk-booking-manager' ),
				'menu_name'         => __( 'Service Tag', 'vk-booking-manager' ),
			),
			array(
				'name'              => __( 'Service Menu Group', 'vk-booking-manager' ),
				'singular_name'     => __( 'Service Menu Group', 'vk-booking-manager' ),
				'search_items'      => __( 'Search service menu group', 'vk-booking-manager' ),
				'all_items'         => __( 'All service menu groups', 'vk-booking-manager' ),
				'parent_item'       => __( 'Parent service menu group', 'vk-booking-manager' ),
				'parent_item_colon' => __( 'Parent service menu group:', 'vk-booking-manager' ),
				'edit_item'         => __( 'Edit service menu group', 'vk-booking-manager' ),
				'update_item'       => __( 'Update service menu group', 'vk-booking-manager' ),
				'add_new_item'      => __( 'Add service menu group', 'vk-booking-manager' ),
				'new_item_name'     => __( 'New Service Menu Group Name', 'vk-booking-manager' ),
				'menu_name'         => __( 'Service Group', 'vk-booking-manager' ),
			),
		);
		// 単数形が既定なら複数形だけの保存値も使わない。
		foreach ( array( null, '', '   ', 'Menu', 'メニュー', __( 'Menu', 'vk-booking-manager' ) ) as $label ) {
			delete_option( Settings_Repository::OPTION_KEY );
			if ( null !== $label ) {
				update_option(
					Settings_Repository::OPTION_KEY,
					array(
						'menu_label'        => $label,
						'menu_label_plural' => 'Plans',
					)
				);
			}
			$actual = $this->register_labels();
			foreach ( $expected as $index => $labels ) {
				foreach ( $labels as $key => $text ) {
					$this->assertSame( $text, $actual[ $index ]->$key, $key );
				}
			}
			$columns = ( new Booking_Admin() )->register_columns( array() );
			$this->assertSame( __( 'Menu', 'vk-booking-manager' ), $columns['vkbm_booking_service'] );
		}
	}

	/**
	 * 基本値の単複と、表示言語ごとの設定との分離を確かめる。
	 *
	 * @return void
	 */
	public function test_vkbm_get_admin_menu_label_text(): void {
		$test_cases = array(
			array( 'プラン', '', 'プラン', 'BM プラン' ),
			array( 'Plan', 'Plans', 'Plans', 'BM Plans' ),
			array( 'Plan', '', 'Plan', 'BM Plan' ),
			array( '<b>Plan</b>', '<em>Plans</em>', 'Plans', 'BM Plans' ),
		);
		foreach ( $test_cases as $case ) {
			// 管理者の表示言語に別の呼び方を登録しても、管理画面は基本値を使う。
			update_option(
				Settings_Repository::OPTION_KEY,
				array(
					'menu_label'        => $case[0],
					'menu_label_plural' => $case[1],
				)
			);
			update_option(
				Multilingual_Labels::OPTION_KEY,
				array(
					determine_locale() => array(
						'menu_label'        => 'Course',
						'menu_label_plural' => 'Courses',
					),
				)
			);
			$this->assertSame( 'Course', vkbm_get_menu_label() );
			$this->assertSame( wp_strip_all_tags( $case[0] ), vkbm_get_custom_base_menu_label() );
			$this->assertSame( $case[2], vkbm_get_custom_base_menu_label_plural() );
			$this->assertSame( wp_strip_all_tags( $case[0] ) . ': 2', vkbm_get_admin_menu_label_text( 'original', '%1$s: %2$d', array( 2 ) ) );
			$labels = $this->register_labels();
			$this->assertSame( $case[3], $labels[0]->menu_name );
			$this->assertSame( $case[2], $labels[0]->name );
			$this->assertSame( wp_strip_all_tags( $case[0] ), $labels[0]->singular_name );
			/* translators: %s: メニューの呼び方。 */
			$this->assertSame( sprintf( __( '%s tag', 'vk-booking-manager' ), wp_strip_all_tags( $case[0] ) ), $labels[1]->name );
			/* translators: %s: メニューの呼び方。 */
			$this->assertSame( sprintf( __( '%s group', 'vk-booking-manager' ), wp_strip_all_tags( $case[0] ) ), $labels[2]->name );
			if ( 'プラン' === $case[0] ) {
				$this->assertSame( 'プランタグ', $labels[1]->name );
				$this->assertSame( 'プラングループ', $labels[2]->name );
			}
			$columns = ( new Booking_Admin() )->register_columns( array() );
			$this->assertSame( wp_strip_all_tags( $case[0] ), $columns['vkbm_booking_service'] );
		}
	}

	/**
	 * 取得済みの呼び方を渡した場合は設定を再取得しない。
	 *
	 * @return void
	 */
	public function test_vkbm_get_admin_menu_label_text_resolved_label(): void {
		$reads       = 0;
		$count_reads = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'pre_option_' . Settings_Repository::OPTION_KEY, $count_reads );
		try {
			// 空文字も取得済みの既定値として扱う。
			$this->assertSame( 'original', vkbm_get_admin_menu_label_text( 'original', '%s', array(), false, '' ) );
			$this->assertSame( 'Plans: 2', vkbm_get_admin_menu_label_text( 'original', '%1$s: %2$d', array( 2 ), true, 'Plans' ) );
			$this->assertSame( 0, $reads );
		} finally {
			remove_filter( 'pre_option_' . Settings_Repository::OPTION_KEY, $count_reads );
		}
	}

	/**
	 * 表示用の呼び方を取り出すときに整形する。
	 *
	 * @return void
	 */
	public function test_vkbm_get_custom_base_menu_label_strips_tags(): void {
		$cases = array(
			array( '<b>Plan & Stay</b>', '<em>Plans & Stays</em>', 'Plan & Stay', 'Plans & Stays' ),
			array( '<b>Plan</b>', '', 'Plan', 'Plan' ),
			array( '<b>Menu</b>', 'Plans', '', '' ),
		);
		foreach ( $cases as $case ) {
			update_option(
				Settings_Repository::OPTION_KEY,
				array(
					'menu_label'        => $case[0],
					'menu_label_plural' => $case[1],
				)
			);
			$this->assertSame( $case[2], vkbm_get_custom_base_menu_label() );
			$this->assertSame( $case[3], vkbm_get_custom_base_menu_label_plural() );
		}
	}

	/**
	 * 英語の管理画面でも、単数・複数と基本値の優先を維持する。
	 *
	 * @return void
	 */
	public function test_register_post_type_english(): void {
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		try {
			update_option( Multilingual_Labels::OPTION_KEY, array( 'en_US' => array( 'menu_label' => 'Course' ) ) );
			$test_cases = array(
				array( 'Plans', 'BM Plans', 'Search Plans', 'No Plans found.' ),
				array( '', 'BM Plan', 'Search Plan', 'No Plan found.' ),
			);
			foreach ( $test_cases as $case ) {
				update_option(
					Settings_Repository::OPTION_KEY,
					array(
						'menu_label'        => 'Plan',
						'menu_label_plural' => $case[0],
					)
				);
				$labels = $this->register_labels();
				$this->assertSame( $case[1], $labels[0]->menu_name );
				$this->assertSame( $case[2], $labels[0]->search_items );
				$this->assertSame( $case[3], $labels[0]->not_found );
				$this->assertSame( 'Edit Plan', $labels[0]->edit_item );
				$this->assertSame( 'Plan tag', $labels[1]->name );
				$this->assertSame( 'Plan group', $labels[2]->name );
				$columns = ( new Booking_Admin() )->register_columns( array() );
				$this->assertSame( 'Plan', $columns['vkbm_booking_service'] );
			}
		} finally {
			restore_previous_locale();
		}
	}

	/**
	 * メニュー編集・設定画面・予約編集の実際の出力を、未設定・既定値・日本語・英語で照合する。
	 *
	 * @return void
	 */
	public function test_admin_screens_use_base_menu_label(): void {
		$menu    = get_post(
			self::factory()->post->create(
				array(
					'post_type'   => Service_Menu_Post_Type::POST_TYPE,
					'post_status' => 'draft',
				)
			)
		);
		$booking = get_post( self::factory()->post->create( array( 'post_type' => 'vkbm_booking' ) ) );
		$summary = new \ReflectionMethod( \VKBookingManager\Admin\Service_Menu_Editor::class, 'render_booking_custom_fields_summary' );
		$summary->setAccessible( true );
		$row = new \ReflectionMethod( \VKBookingManager\Admin\Provider_Settings_Page::class, 'render_booking_custom_field_row' );
		$row->setAccessible( true );
		$page       = new \VKBookingManager\Admin\Provider_Settings_Page(
			new \VKBookingManager\ProviderSettings\Settings_Service(
				new Settings_Repository(),
				new \VKBookingManager\ProviderSettings\Settings_Sanitizer()
			)
		);
		$test_cases = array(
			array(
				'test_condition_name' => '未設定なら従来表記',
				'label'               => '',
				'plural'              => '',
				'english'             => false,
				'summary'             => 'このサービスメニューの予約で、お客様に入力してもらう項目です。',
				'select'              => 'メニューを選択',
				'empty'               => 'サービスメニューが登録されていません。',
				'legend'              => '「年齢」を表示するサービスメニュー',
			),
			array(
				'test_condition_name' => '既定値なら従来表記',
				'label'               => 'メニュー',
				'plural'              => '',
				'english'             => false,
				'summary'             => 'このサービスメニューの予約で、お客様に入力してもらう項目です。',
				'select'              => 'メニューを選択',
				'empty'               => 'サービスメニューが登録されていません。',
				'legend'              => '「年齢」を表示するサービスメニュー',
			),
			array(
				'test_condition_name' => '日本語の基本値を使用',
				'label'               => 'プラン',
				'plural'              => '',
				'english'             => false,
				'summary'             => 'このプランの予約で、お客様に入力してもらう項目です。',
				'select'              => 'プランを選択',
				'empty'               => 'プランが登録されていません。',
				'legend'              => '「年齢」を表示するプラン',
			),
			array(
				'test_condition_name' => '英語は個別操作と一覧で単複を使い分ける',
				'label'               => 'Plan',
				'plural'              => 'Plans',
				'english'             => true,
				'summary'             => 'These are the items customers fill in when booking this Plan.',
				'select'              => 'Select Plan',
				'empty'               => 'No Plans have been registered.',
				'legend'              => 'Plans that display “年齢”',
			),
		);
		foreach ( $test_cases as $case ) {
			if ( $case['english'] ) {
				switch_to_locale( 'en_US' );
				unload_textdomain( 'vk-booking-manager', true );
			}
			try {
				// 表示言語別の値ではなく基本値が使われることも確認する。
				update_option(
					Multilingual_Labels::OPTION_KEY,
					array(
						'en_US' => array( 'menu_label' => 'Course' ),
						'ja'    => array( 'menu_label' => 'コース' ),
					)
				);
				update_option(
					Settings_Repository::OPTION_KEY,
					array(
						'menu_label'        => $case['label'],
						'menu_label_plural' => $case['plural'],
					)
				);
				ob_start();
				$summary->invoke( new \VKBookingManager\Admin\Service_Menu_Editor(), $menu );
				$html = ob_get_clean();
				$this->assertStringContainsString( $case['summary'], $html, $case['test_condition_name'] );
				$html = $row->invoke(
					$page,
					'0',
					array(
						'id'       => 'age',
						'label'    => '年齢',
						'type'     => 'text',
						'required' => false,
						'target'   => 'selected',
						'menu_ids' => array(),
					),
					''
				);
				$this->assertStringContainsString( $case['empty'], $html, $case['test_condition_name'] );
				$this->assertStringContainsString( $case['legend'], $html, $case['test_condition_name'] );
				ob_start();
				( new Booking_Admin() )->render_meta_box( $booking );
				$html = ob_get_clean();
				$this->assertStringContainsString( $case['select'], $html, $case['test_condition_name'] );
				if ( 'プラン' === $case['label'] ) {
					$this->assertStringNotContainsString( '。 ', $html );
				}
				if ( $case['label'] && 'メニュー' !== $case['label'] ) {
					$this->assertStringNotContainsString( 'サービスメニュー', $html, $case['test_condition_name'] );
				}
			} finally {
				if ( $case['english'] ) {
					restore_previous_locale();
				}
			}
		}
	}

	/**
	 * 料金非表示の説明全体に基本の呼び方を反映する。
	 *
	 * @return void
	 */
	public function test_render_base_price_field(): void {
		$menu   = get_post( self::factory()->post->create( array( 'post_type' => Service_Menu_Post_Type::POST_TYPE ) ) );
		$method = new \ReflectionMethod( \VKBookingManager\Admin\Service_Menu_Editor::class, 'render_base_price_field' );
		$method->setAccessible( true );
		$test_cases = array(
			array(
				'label'    => '',
				'expected' => '保険診療やお月謝制など、予約のときに料金を出さないメニューで使います。チェックすると、メニュー一覧・予約画面・予約確認メールに料金が表示されません。',
			),
			array(
				'label'    => 'メニュー',
				'expected' => '保険診療やお月謝制など、予約のときに料金を出さないメニューで使います。チェックすると、メニュー一覧・予約画面・予約確認メールに料金が表示されません。',
			),
			array(
				'label'    => 'プラン',
				'expected' => '保険診療やお月謝制など、予約のときに料金を出さないプランで使います。チェックすると、プラン一覧・予約画面・予約確認メールに料金が表示されません。',
			),
		);
		foreach ( $test_cases as $case ) {
			// 説明の段落だけを取り出し、従来表記と呼び方の統一を照合する。
			update_option( Settings_Repository::OPTION_KEY, array( 'menu_label' => $case['label'] ) );
			ob_start();
			$method->invoke( new \VKBookingManager\Admin\Service_Menu_Editor(), $menu, false );
			$html = ob_get_clean();
			$this->assertSame( 1, preg_match( '/<p[^>]*id="vkbm-hide-price-description"[^>]*>(.*?)<\/p>/s', $html, $matches ) );
			$description = trim( wp_strip_all_tags( $matches[1] ) );
			$this->assertSame( $case['expected'], $description );
			if ( 'プラン' === $case['label'] ) {
				$this->assertStringNotContainsString( 'メニュー', $description );
			}
		}
	}

	/**
	 * 指名・指定の説明は管理画面の基本の呼び方を使う。
	 *
	 * @return void
	 */
	public function test_vkbm_get_resource_selection_strings(): void {
		foreach ( array( 'salon', 'lodging' ) as $preset ) {
			update_option( Settings_Repository::OPTION_KEY, array( 'industry_preset' => $preset ) );
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
			$defaults = vkbm_get_resource_selection_strings();
			update_option(
				Settings_Repository::OPTION_KEY,
				array(
					'industry_preset' => $preset,
					'menu_label'      => 'プラン',
				)
			);
			$actual = vkbm_get_resource_selection_strings();
			foreach ( $defaults as $key => $text ) {
				if ( false !== strpos( $text, 'メニュー' ) ) {
					$this->assertStringContainsString( 'プラン', $actual[ $key ], $key );
					$this->assertStringNotContainsString( 'メニュー', $actual[ $key ], $key );
				}
			}
		}
		// 英語では単数の所有格と複数の対象を区別する。
		switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		try {
			foreach ( array( 'salon', 'lodging' ) as $preset ) {
				update_option(
					Settings_Repository::OPTION_KEY,
					array(
						'industry_preset'   => $preset,
						'menu_label'        => 'Plan',
						'menu_label_plural' => 'Plans',
					)
				);
				\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
				$actual = vkbm_get_resource_selection_strings();
				$this->assertStringContainsString( "this Plan's minimum participants", $actual['exclusive_minimum_condition'], $preset );
				$this->assertStringContainsString( 'for Plans that', $actual['exclusive_minimum_condition'], $preset );
				$this->assertStringNotContainsString( "Plans's", $actual['exclusive_minimum_condition'], $preset );
			}
		} finally {
			restore_previous_locale();
		}
		\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
	}
	/**
	 * 周辺画面と個人データ出力が基本値だけを使い、出力構造を維持する。
	 *
	 * @return void
	 */
	public function test_peripheral_admin_menu_labels(): void {
		// 予約と関連するメニューを用意する。
		$menu_id    = self::factory()->post->create(
			array(
				'post_type'  => Service_Menu_Post_Type::POST_TYPE,
				'post_title' => 'Test service',
			)
		);
		$booking_id = self::factory()->post->create( array( 'post_type' => 'vkbm_booking' ) );
		update_post_meta( $booking_id, '_vkbm_booking_customer_email', 'labels@example.com' );
		update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
		$cases      = array(
			array( '', '', 'メニュー', 'サービスメニューが選ばれていません。サービスメニューにチェックを入れるか、「すべて」を選んでください。' ),
			array( 'Menu', '', 'メニュー', 'サービスメニューが選ばれていません。サービスメニューにチェックを入れるか、「すべて」を選んでください。' ),
			array( 'メニュー', '', 'メニュー', 'サービスメニューが選ばれていません。サービスメニューにチェックを入れるか、「すべて」を選んでください。' ),
			array( 'プラン', 'プラン', 'プラン', 'プランが選ばれていません。プランにチェックを入れるか、「すべて」を選んでください。' ),
			array( 'Plan', 'Plans', 'Plan', 'No Plans are selected. Check a Plan or choose "All".' ),
		);
		$saved_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$customer_id = self::factory()->user->create();
		wp_update_post(
			array(
				'ID'          => $booking_id,
				'post_author' => $customer_id,
			)
		);
		update_post_meta( $booking_id, '_vkbm_booking_total_end', '2000-01-01 12:00:00' );

		$exporter = new \VKBookingManager\Bookings\Booking_Privacy_Exporter();
		$dialog   = new \VKBookingManager\Bookings\Booking_Anonymize_Bulk_Action( new \VKBookingManager\Bookings\Booking_Anonymizer() );
		foreach ( $cases as $case ) {
			if ( 'Plan' === $case[0] ) {
				unload_textdomain( 'vk-booking-manager', true );
			}
			update_option(
				Settings_Repository::OPTION_KEY,
				array(
					'menu_label'        => $case[0],
					'menu_label_plural' => $case[1],
				)
			);
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
			// 表示言語ごとの値は管理画面に混ぜない。
			update_option(
				Multilingual_Labels::OPTION_KEY,
				array(
					'ja'    => array( 'menu_label' => '別の呼び方' ),
					'en_US' => array( 'menu_label' => 'Different' ),
				)
			);
			$result = \VKBookingManager\Common\Booking_Custom_Fields::sanitize_definitions_input(
				array(
					array(
						'label'    => 'Question',
						'target'   => 'selected',
						'menu_ids' => array(),
					),
				)
			);
			$this->assertSame( $case[3], $result['errors'][0] );
			$this->assertSame( 'menu_ids', $result['error_fields'][0] );
			$export = $exporter->export_bookings( 'labels@example.com' );
			$this->assertSame( 'vkbm-bookings', $export['data'][0]['group_id'] );
			$this->assertSame( 'booking-' . $booking_id, $export['data'][0]['item_id'] );
			$this->assertContains(
				array(
					'name'  => $case[2],
					'value' => 'Test service',
				),
				$export['data'][0]['data']
			);
			$expected = 'Plan' === $case[0] ? 'Date and time, Plan, price, and reservation status are kept, so sales and booking counts do not change.' : '日時・' . $case[2] . '・料金・予約ステータスは残るため、売上や件数の集計は変わりません。';
			$this->assertSame( $expected, $dialog->get_dialog_strings()['bodyKept'] );
			// 消去結果の未設定表示と多言語設定の案内を実際に組み立てる。
			$eraser      = new \VKBookingManager\Bookings\Booking_Privacy_Eraser( new \VKBookingManager\Bookings\Booking_Anonymizer() );
			$list_method = new \ReflectionMethod( $eraser, 'format_booking_list' );
			$list_method->setAccessible( true );
			delete_post_meta( $booking_id, '_vkbm_booking_service_id' );
			$list = $list_method->invoke( $eraser, array( $booking_id ), true );
			$this->assertStringContainsString( 'Plan' === $case[0] ? 'Plan not set' : $case[2] . '未設定', $list );
			update_post_meta( $booking_id, '_vkbm_booking_service_id', $menu_id );
			$panel       = new \VKBookingManager\Multilingual\Multilingual_Settings_Panel( array(), false, false, '' );
			$link_method = new \ReflectionMethod( $panel, 'get_service_menu_list_link' );
			$link_method->setAccessible( true );
			$this->assertSame( $case[2], wp_strip_all_tags( $link_method->invoke( $panel ) ) );
			$notices      = new \VKBookingManager\Admin\Setup_Notices();
			$setup_method = new \ReflectionMethod( $notices, 'get_setup_items' );
			$setup_method->setAccessible( true );
			$items          = array_column( $setup_method->invoke( $notices ), null, 'id' );
			$expected_setup = 'Plan' === $case[0] ? 'Service not registered yet. First, add a Plan.' : ( 'プラン' === $case[0] ? 'サービスがまだ登録されていません。まず、プランを追加してください。' : 'サービスがまだ登録されていません。まず、サービスメニューを追加してください。' );
			$this->assertSame( $expected_setup, $items['service_menu']['message'] );
			$deletion = new \VKBookingManager\Bookings\Booking_User_Deletion();
			ob_start();
			$deletion->render_confirmation( wp_get_current_user(), array( $customer_id ) );
			$confirmation  = ob_get_clean();
			$expected_kept = 'Plan' === $case[0] ? 'Dates, Plans, prices, and reservation statuses stay, so sales and booking totals do not change.' : '日時・' . $case[2] . '・料金・予約ステータスは残るため、売上や件数の集計は変わりません。';
			$this->assertStringContainsString( $expected_kept, $confirmation );
			$siteguard = $this->createMock( \VKBookingManager\Integrations\SiteGuard\SiteGuard_Rest_Api_Check::class );
			$siteguard->method( 'is_blocking_reservation_requests' )->willReturn( true );
			$notices = new \VKBookingManager\Admin\Setup_Notices( $siteguard );
			ob_start();
			$notices->render_siteguard_rest_api_notice();
			$notice = ob_get_clean();
			$this->assertStringContainsString( 'Plan' === $case[0] ? 'cannot see any Plans.' : 'お客様には' . $case[2] . 'が表示されません。', $notice );
			// 共有されている従来の翻訳は、設定を変えても置き換わらない。
			$this->assertSame( 'Plan' === $case[0] ? 'Menu' : 'メニュー', __( 'Menu', 'vk-booking-manager' ) );
		}
		wp_set_current_user( $saved_user );
	}

	/**
	 * ブロック設定への受け渡しで単数形・複数形と空欄を維持する。
	 *
	 * @return void
	 */
	public function test_localize_editor_menu_labels(): void {
		$handle       = generate_block_asset_handle( 'vk-booking-manager/menu-loop', 'editorScript' );
		$saved_script = isset( wp_scripts()->registered[ $handle ] ) ? clone wp_scripts()->registered[ $handle ] : null;
		wp_register_script( $handle, '/menu-loop.js', array(), '1', true );
		$block = new \VKBookingManager\Blocks\Menu_Loop_Block();
		foreach ( array( array( '', '' ), array( 'Menu', 'Menus' ), array( 'メニュー', '' ), array( 'プラン', 'プラン' ), array( 'Plan', 'Plans' ) ) as $case ) {
			update_option(
				Settings_Repository::OPTION_KEY,
				array(
					'menu_label'        => $case[0],
					'menu_label_plural' => $case[1],
				)
			);
			\VKBookingManager\ProviderSettings\Industry_Presets::clear_cache();
			// 前のケースの出力で判定が通らないよう、受け渡しデータを初期化する。
			wp_scripts()->add_data( $handle, 'data', '' );
			$block->localize_editor_menu_labels();
			$data     = wp_scripts()->get_data( $handle, 'data' );
			$expected = in_array( $case[0], array( '', 'Menu', 'メニュー' ), true ) ? array( '', '' ) : $case;
			$this->assertStringContainsString( '"menuLabel":' . wp_json_encode( $expected[0] ), $data );
			$this->assertStringContainsString( '"menuLabelPlural":' . wp_json_encode( $expected[1] ), $data );
		}
		wp_deregister_script( $handle );
		if ( null !== $saved_script ) {
			wp_scripts()->registered[ $handle ] = $saved_script;
		}
	}
}
