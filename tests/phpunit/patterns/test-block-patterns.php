<?php
/**
 * サービスメニュー詳細ページ用ブロックパターンのテスト。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\Patterns;

use VKBookingManager\Patterns\Block_Patterns;
use VKBookingManager\PostTypes\Service_Menu_Post_Type;
use WP_Block_Pattern_Categories_Registry;
use WP_Block_Type_Registry;
use WP_Block_Patterns_Registry;
use WP_UnitTestCase;

/**
 * Block_Patterns と src/patterns/ のパターンファイルを確かめる。
 *
 * パターンファイルを足すと、このテストの対象にも自動で入る。
 *
 * @group patterns
 */
class Block_Patterns_Test extends WP_UnitTestCase {

	/**
	 * テスト用に作ったパターンファイルのディレクトリ。
	 *
	 * @var string
	 */
	private $fixture_dir = '';

	/**
	 * パターンが使う VK Blocks（無料版）のブロック名。
	 *
	 * テスト環境には VK Blocks が無いため、テストの中でブロック名だけを登録する。
	 */
	private const VK_BLOCKS = array( 'vk-blocks/slider', 'vk-blocks/slider-item', 'vk-blocks/faq2', 'vk-blocks/faq2-q', 'vk-blocks/faq2-a' );

	/**
	 * VK Blocks が無いサイトでは登録されないパターンのスラッグ。
	 */
	private const VK_BLOCKS_PATTERNS = array( 'vk-booking-manager/faq-open', 'vk-booking-manager/slider-introduction' );

	/**
	 * スライダーを使うパターンのスラッグ。
	 */
	private const SLIDER_PATTERNS = array( 'vk-booking-manager/slider-introduction' );

	/**
	 * ページ全体のパターンと、参照する部品（上から順）。
	 */
	private const PAGE_PATTERNS = array(
		'page-activity'     => array( 'gallery-introduction', 'recommended-for', 'feature-three-rows', 'flow-numbered-steps', 'overview-table', 'notice-box', 'cancellation-fee-table', 'faq-accordion' ),
		'page-lodging'      => array( 'photo-introduction', 'basic-information-table', 'included-and-not-included', 'faq-accordion', 'access-directions' ),
		'page-salon-lesson' => array( 'photo-introduction', 'recommended-for', 'usage-guide', 'flow-three-steps', 'staff-introduction', 'notice-box', 'faq-accordion' ),
	);

	/**
	 * テストの前から登録されていた VK Blocks のブロック（名前をキーにした配列）。
	 *
	 * @var array<string,\WP_Block_Type>
	 */
	private $original_vk_blocks = array();

	/**
	 * テストの前の VK Blocks の登録状態を控える。
	 */
	public function set_up(): void {
		parent::set_up();

		$registry                 = WP_Block_Type_Registry::get_instance();
		$this->original_vk_blocks = array_filter(
			array_combine( self::VK_BLOCKS, array_map( array( $registry, 'get_registered' ), self::VK_BLOCKS ) )
		);
	}

	/**
	 * テスト用のファイルと登録を片付ける。
	 */
	public function tear_down(): void {
		if ( $this->fixture_dir ) {
			array_map( 'unlink', glob( $this->fixture_dir . '/*.php' ) );
			rmdir( $this->fixture_dir );
			$this->fixture_dir = '';
		}

		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( $registry->get_all_registered() as $pattern ) {
			if ( 0 === strpos( $pattern['name'], 'vkbm-test/' ) || in_array( $pattern['name'], self::VK_BLOCKS_PATTERNS, true ) ) {
				unregister_block_pattern( $pattern['name'] );
			}
		}

		// VK Blocks のブロックを、テストの前の登録状態に戻す。
		$this->set_vk_blocks_available( false );
		foreach ( $this->original_vk_blocks as $block_type ) {
			register_block_type( $block_type );
		}

		parent::tear_down();
	}

	/**
	 * VK Blocks があれば全パターンファイルが、無ければ VK Blocks を使うパターンを除いて、サービスメニュー専用のパターンとして登録されること。
	 */
	public function test_register_patterns(): void {
		$all = array();
		foreach ( $this->get_pattern_files() as $file ) {
			$all[] = get_file_data( $file, Block_Patterns::HEADERS )['slug'];
		}

		$cases = array(
			'VK Blocks がある => 全件を登録する'               => array(
				'vk_blocks' => true,
				'expected'  => $all,
			),
			'VK Blocks が無い => VK Blocks を使うパターンだけ除く' => array(
				'vk_blocks' => false,
				'expected'  => array_values( array_diff( $all, self::VK_BLOCKS_PATTERNS ) ),
			),
		);

		$this->assertNotEmpty( $all );
		foreach ( $cases as $message => $case ) {
			$this->set_vk_blocks_available( $case['vk_blocks'] );
			$registered = ( new Block_Patterns() )->register_patterns();

			$this->assertEqualsCanonicalizing( $case['expected'], $registered, $message );
			foreach ( $registered as $slug ) {
				$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
				$this->assertSame( array( Service_Menu_Post_Type::POST_TYPE ), $pattern['postTypes'], $slug );
			}
		}
	}

	/**
	 * スライダーを使うパターンは、自動再生が切れていること。
	 */
	public function test_slider_autoplay_is_off(): void {
		$this->set_vk_blocks_available( true );
		$with_slider = array();

		foreach ( ( new Block_Patterns() )->register_patterns() as $slug ) {
			$sliders = $this->find_blocks( $this->get_resolved_blocks( $slug ), 'vk-blocks/slider' );
			foreach ( $sliders as $slider ) {
				// ブロックの属性（編集画面）と data 属性（公開画面の動作）の両方を確かめる。
				$this->assertFalse( $slider['attrs']['autoPlay'], $slug );
				$this->assertSame( 1, preg_match( '/data-vkb-slider="([^"]*)"/', $slider['innerHTML'], $matches ), $slug );
				$this->assertFalse( json_decode( html_entity_decode( $matches[1] ), true )['autoPlay'], $slug );
			}
			if ( $sliders ) {
				$with_slider[] = $slug;
			}
		}

		// スライダーを含むはずのパターンから、実際に見つかっていること。
		$this->assertEqualsCanonicalizing( self::SLIDER_PATTERNS, $with_slider );
	}

	/**
	 * 開いたまま並べる FAQ は、サイトの設定に関わらず開閉しない指定になっていること。
	 */
	public function test_faq_open_disables_accordion(): void {
		$this->set_vk_blocks_available( true );
		( new Block_Patterns() )->register_patterns();
		$faqs = $this->find_blocks( $this->get_resolved_blocks( 'vk-booking-manager/faq-open' ), 'vk-blocks/faq2' );

		$this->assertCount( 3, $faqs );
		foreach ( $faqs as $faq ) {
			$this->assertSame( 'disable', $faq['attrs']['showContent'] );
		}
	}

	/**
	 * ページ全体のパターンは、部品の中身を持たず、登録済みの部品を決まった順に参照すること。
	 */
	public function test_page_patterns_reference_parts(): void {
		// VK Blocks が無くても、ページ全体のパターンの部品はすべて登録される。
		$this->set_vk_blocks_available( false );
		( new Block_Patterns() )->register_patterns();
		$registry = WP_Block_Patterns_Registry::get_instance();

		foreach ( self::PAGE_PATTERNS as $page => $parts ) {
			$pattern  = $registry->get_registered( 'vk-booking-manager/' . $page );
			$expected = array();
			foreach ( $parts as $part ) {
				$slug = 'vk-booking-manager/' . $part;
				$this->assertTrue( $registry->is_registered( $slug ), "{$page}: {$slug}" );
				$expected[] = '<!-- wp:pattern {"slug":"' . $slug . '"} /-->';
			}

			$this->assertSame( implode( "\n\n", $expected ), $pattern['content'], $page );
			// 参照は、すべて部品の実ブロックに展開される。
			$this->assertSame( array(), $this->find_blocks( $this->get_resolved_blocks( 'vk-booking-manager/' . $page ), 'core/pattern' ), $page );
		}

		$pages = array();
		foreach ( $this->get_pattern_files() as $file ) {
			$headers = get_file_data( $file, Block_Patterns::HEADERS );
			if ( 'page' === $headers['scope'] ) {
				$pages[] = basename( $file, '.php' );
				$this->assertSame( 'vk-booking-manager-full-page', $headers['categories'], $file );
			}
		}
		$this->assertEqualsCanonicalizing( array_keys( self::PAGE_PATTERNS ), $pages );
	}

	/**
	 * 表の見出しセルに、列見出しは scope="col"、左列の項目名は scope="row" が付くこと。
	 */
	public function test_table_header_cells(): void {
		( new Block_Patterns() )->register_patterns();

		// パターンのスラッグ => 列見出しの数と、項目名の行の数。
		$cases = array(
			'basic-information-table' => array( 0, 5 ),
			'facility-photo-table'    => array( 0, 4 ),
			'option-fee-table'        => array( 3, 3 ),
			'cancellation-fee-table'  => array( 2, 4 ),
			'overview-table'          => array( 0, 4 ),
		);

		foreach ( $cases as $slug => $counts ) {
			$content = WP_Block_Patterns_Registry::get_instance()->get_registered( 'vk-booking-manager/' . $slug )['content'];

			$this->assertSame( $counts[0], substr_count( $content, '<th scope="col">' ), "{$slug}: col" );
			$this->assertSame( $counts[1], substr_count( $content, '<th scope="row">' ), "{$slug}: row" );
			$this->assertSame( $counts[1], preg_match_all( '#<tr><th scope="row">#', $content ), "{$slug}: first cell" );
		}
	}

	/**
	 * 6 個のカテゴリーが登録されること。
	 */
	public function test_register_categories(): void {
		$categories = Block_Patterns::get_categories();
		$this->assertCount( 6, $categories );

		foreach ( array_keys( $categories ) as $slug ) {
			$this->assertStringStartsWith( Block_Patterns::SLUG_PREFIX . '-', $slug );
			$this->assertTrue( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( $slug ), $slug );
		}
	}

	/**
	 * 先頭コメントの 8 項目がそろい、値が決まりどおりで、Slug が重複しないこと。
	 */
	public function test_pattern_headers(): void {
		$slugs = array();

		foreach ( $this->get_pattern_files() as $file ) {
			$headers = get_file_data( $file, Block_Patterns::HEADERS );
			$name    = basename( $file, '.php' );

			foreach ( $headers as $key => $value ) {
				$this->assertNotSame( '', $value, "{$name}: {$key}" );
			}

			$this->assertSame( Block_Patterns::SLUG_PREFIX . '/' . $name, $headers['slug'], $name );
			$this->assertEmpty( array_diff( $this->split( $headers['categories'] ), array_keys( Block_Patterns::get_categories() ) ), "{$name}: Categories" );
			$this->assertEmpty( array_diff( $this->split( $headers['layout'] ), array( 'stack', 'split', 'split-rows', 'grid' ) ), "{$name}: Layout" );
			$this->assertEmpty( array_diff( preg_split( '/\s*[,+]\s*/', $headers['images'] ), array( 'photo', 'person', 'figure', 'none' ) ), "{$name}: Images" );
			$this->assertContains( $headers['scope'], array( 'page', 'section', 'part' ), "{$name}: Scope" );

			$slugs[] = $headers['slug'];
		}

		$this->assertSame( array_values( array_unique( $slugs ) ), $slugs );
	}

	/**
	 * 先頭コメントの文字列が、同じ原文と文脈で翻訳関数にも渡されていること（POT に拾われるための宣言の確認）。
	 */
	public function test_pattern_header_strings_are_declared(): void {
		$captured = array();
		$capture  = static function ( $translation, $text, $context ) use ( &$captured ) {
			$captured[] = $context . '|' . $text;
			return $translation;
		};

		foreach ( $this->get_pattern_files() as $file ) {
			$headers  = get_file_data( $file, Block_Patterns::HEADERS );
			$captured = array();

			add_filter( 'gettext_with_context', $capture, 10, 3 );
			ob_start();
			include $file;
			ob_end_clean();
			remove_filter( 'gettext_with_context', $capture, 10 );

			$expected = array(
				'Pattern title|' . $headers['title'],
				'Pattern description|' . $headers['description'],
			);
			foreach ( $this->split( $headers['keywords'] ) as $keyword ) {
				$expected[] = 'Pattern keyword|' . $keyword;
			}

			$this->assertEqualsCanonicalizing( $expected, $captured, basename( $file ) );
		}
	}

	/**
	 * 日本語のサイトでは、タイトル・説明文・キーワード・カテゴリー名が日本語になること。
	 */
	public function test_build_pattern_args_translated_into_japanese(): void {
		if ( getenv( 'VK_BOOKING_MANAGER_SKIP_I18N_TESTS' ) || getenv( 'VKBM_SKIP_I18N_TESTS' ) ) {
			$this->markTestSkipped( '翻訳ファイルのテストをスキップする指定があります。' );
		}

		switch_to_locale( 'ja' );
		unload_textdomain( 'vk-booking-manager' );
		load_textdomain( 'vk-booking-manager', dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo', 'ja' );

		$patterns = new Block_Patterns();
		$japanese = '/[ぁ-んァ-ヶ一-龠]/u';
		$checked  = array();
		foreach ( $this->get_pattern_files() as $file ) {
			$args = $patterns->build_pattern_args( get_file_data( $file, Block_Patterns::HEADERS ) );
			$name = basename( $file );

			$checked[ "{$name}: title" ]       = $args['title'];
			$checked[ "{$name}: description" ] = $args['description'];
			// FAQ のように、日本語の訳も英字のままにするキーワードがあるため、まとめて確かめる。
			$checked[ "{$name}: keywords" ] = implode( ',', $args['keywords'] );
		}
		foreach ( Block_Patterns::get_categories() as $slug => $label ) {
			$checked[ $slug ] = $label;
		}

		unload_textdomain( 'vk-booking-manager' );
		restore_previous_locale();

		foreach ( $checked as $message => $text ) {
			$this->assertMatchesRegularExpression( $japanese, $text, $message );
		}
	}

	/**
	 * 本文のブロックのマークアップが壊れておらず、パターンの決まりを守っていること。
	 */
	public function test_pattern_content(): void {
		// VK Blocks を使うパターンの本文も検証の対象にする。
		$this->set_vk_blocks_available( true );
		$registered = ( new Block_Patterns() )->register_patterns();
		$this->assertCount( count( $this->get_pattern_files() ), $registered );

		foreach ( $registered as $slug ) {
			// ページ全体のパターンは、参照先の部品を展開した本文を検証する。
			$blocks  = $this->get_resolved_blocks( $slug );
			$content = serialize_blocks( $blocks );

			// 解析して書き戻した結果が元と一致する（開始と終了の対応や属性の JSON が壊れていない）。
			$source = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
			$this->assertSame( $source, serialize_blocks( parse_blocks( $source ) ), $slug );
			// ブロックの外に取り残された文字が無い。
			$this->assertSame( array(), $this->get_stray_html( $blocks ), $slug );

			// 見出しの直後のカラム・表・開閉式には、決まりの上の余白が指定されている。
			$this->assert_margin_after_heading( $blocks, $slug );

			// h1・全幅・幅広・<style> を使わない。
			$this->assertDoesNotMatchRegularExpression( '/<h1[\s>]|"level":1[,}]/', $content, "{$slug}: h1" );
			$this->assertDoesNotMatchRegularExpression( '/"align":"(full|wide)"|\balign(full|wide)\b/', $content, "{$slug}: align" );
			$this->assertStringNotContainsString( '<style', $content, "{$slug}: style" );

			// 丸い画像（顔写真）には、角丸のクラスを付けない。
			$this->assertDoesNotMatchRegularExpression( '/class="[^"]*(is-style-rounded[^"]*is-vk-radius|is-vk-radius[^"]*is-style-rounded)/', $content, "{$slug}: rounded" );

			// 画像は同梱のものだけで、alt は空にする。
			preg_match_all( '/<img\s[^>]*>/', $content, $images );
			foreach ( $images[0] as $image ) {
				$this->assertStringContainsString( 'src="' . esc_url( Block_Patterns::get_placeholder_image_url() ) . '"', $image, $slug );
				$this->assertStringContainsString( 'alt=""', $image, $slug );
			}

			// 見出しは h2 から始め、レベルを飛ばさない。
			preg_match_all( '/<h([1-6])[\s>]/', $content, $headings );
			$previous = 1;
			foreach ( $headings[1] as $level ) {
				$this->assertGreaterThanOrEqual( 2, (int) $level, $slug );
				$this->assertLessThanOrEqual( $previous + 1, (int) $level, $slug );
				$previous = (int) $level;
			}
		}

		$this->assertFileExists( dirname( __DIR__, 3 ) . '/assets/images/patterns/placeholder.png' );
	}

	/**
	 * 節の中の組どうしの余白が、次の節との境目より広くならない指定になっていること。
	 */
	public function test_group_spacing(): void {
		$this->set_vk_blocks_available( true );
		$registered = ( new Block_Patterns() )->register_patterns();
		foreach ( $registered as $slug ) {
			// どのパターンも、縦に並ぶ組の間に spacing|70 以上を指定しない。
			$this->assert_group_spacing( $this->get_resolved_blocks( $slug ), $slug );
		}

		$prefix  = 'vk-booking-manager/';
		$feature = $this->find_blocks( $this->get_resolved_blocks( $prefix . 'feature-three-rows' ), 'core/columns' );
		$margins = array();
		foreach ( $feature as $row ) {
			$margins[] = $row['attrs']['style']['spacing']['margin']['top'] ?? '';
		}
		$this->assertSame( array( 'var:preset|spacing|50', 'var:preset|spacing|60', 'var:preset|spacing|60' ), $margins, 'feature-three-rows' );

		$staff = $this->find_blocks( $this->get_resolved_blocks( $prefix . 'staff-introduction' ), 'core/columns' );
		$this->assertSame( 'var:preset|spacing|50', $staff[0]['attrs']['style']['spacing']['blockGap']['top'] ?? '', 'staff-introduction' );
	}

	/**
	 * 未登録のブロックを 1 つでも含むパターンは登録されないこと。
	 */
	public function test_register_patterns_with_unregistered_block(): void {
		$cases = array(
			'core だけ'       => array(
				'content'  => "<!-- wp:paragraph -->\n<p>a</p>\n<!-- /wp:paragraph -->",
				'expected' => true,
			),
			'未登録ブロックだけ'     => array(
				'content'  => '<!-- wp:vkbm-test/missing /-->',
				'expected' => false,
			),
			'入れ子の中に未登録ブロック' => array(
				'content'  => "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:vkbm-test/missing /--></div>\n<!-- /wp:group -->",
				'expected' => false,
			),
		);

		$this->fixture_dir = get_temp_dir() . 'vkbm-patterns-' . wp_generate_password( 8, false );
		mkdir( $this->fixture_dir );

		$index = 0;
		foreach ( $cases as $case ) {
			file_put_contents(
				$this->fixture_dir . "/case-{$index}.php",
				"<?php\n/**\n * Title: Case {$index}\n * Slug: vkbm-test/case-{$index}\n */\n?>\n" . $case['content']
			);
			++$index;
		}
		// クラスファイルはパターンとして扱わない。
		file_put_contents( $this->fixture_dir . '/class-dummy.php', "<?php\n/**\n * Title: Dummy\n * Slug: vkbm-test/dummy\n */\n" );

		$registered = ( new Block_Patterns( $this->fixture_dir ) )->register_patterns();

		$index = 0;
		foreach ( $cases as $message => $case ) {
			$this->assertSame( $case['expected'], in_array( "vkbm-test/case-{$index}", $registered, true ), $message );
			++$index;
		}
		$this->assertNotContains( 'vkbm-test/dummy', $registered );
	}

	/**
	 * ブロックの開始コメントから、未登録のブロック名だけが返ること。
	 */
	public function test_get_unregistered_block_names(): void {
		$cases = array(
			'名前空間の省略は core'  => array(
				'content'  => '<!-- wp:paragraph --><!-- /wp:paragraph -->',
				'expected' => array(),
			),
			'未登録の core ブロック' => array(
				'content'  => '<!-- wp:vkbm-missing /-->',
				'expected' => array( 'core/vkbm-missing' ),
			),
			'重複は 1 つにまとめる'   => array(
				'content'  => '<!-- wp:vkbm-test/a {"x":1} /--><!-- wp:vkbm-test/a /--><!-- wp:vkbm-test/b /-->',
				'expected' => array( 'vkbm-test/a', 'vkbm-test/b' ),
			),
		);

		foreach ( $cases as $message => $case ) {
			$this->assertSame( $case['expected'], ( new Block_Patterns() )->get_unregistered_block_names( $case['content'] ), $message );
		}
	}

	/**
	 * Title か Slug が無い先頭コメントは登録対象にならないこと。
	 */
	public function test_build_pattern_args(): void {
		$cases = array(
			'Title なし' => array(
				'headers'  => array(
					'title' => '',
					'slug'  => 'vkbm-test/a',
				),
				'expected' => false,
			),
			'Slug なし'  => array(
				'headers'  => array(
					'title' => 'A',
					'slug'  => '',
				),
				'expected' => false,
			),
			'両方あり'     => array(
				'headers'  => array(
					'title' => 'A',
					'slug'  => 'vkbm-test/a',
				),
				'expected' => true,
			),
		);

		foreach ( $cases as $message => $case ) {
			$this->assertSame( $case['expected'], null !== ( new Block_Patterns() )->build_pattern_args( $case['headers'] ), $message );
		}
	}

	/**
	 * 開催概要の表に、専用クラスがブロックの追加クラスと HTML の両方で付くこと。
	 */
	public function test_overview_table_has_dedicated_class(): void {
		( new Block_Patterns() )->register_patterns();
		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'vk-booking-manager/overview-table' );
		$tables  = array_values(
			array_filter(
				parse_blocks( $pattern['content'] ),
				static function ( array $block ): bool {
					return 'core/table' === $block['blockName'];
				}
			)
		);

		$this->assertCount( 1, $tables );
		$this->assertSame( 'vkbm-pattern-overview-table', $tables[0]['attrs']['className'] );
		$this->assertStringContainsString( 'class="wp-block-table vkbm-pattern-overview-table"', $tables[0]['innerHTML'] );
	}

	/**
	 * 見出しの下の短い説明の段落に、改行位置を整えるクラスがブロックの追加クラスと HTML の両方で付くこと。
	 */
	public function test_phrase_paragraphs_have_class(): void {
		// VK Blocks を使うパターンも対象にする。
		$this->set_vk_blocks_available( true );
		( new Block_Patterns() )->register_patterns();

		// パターンのスラッグと、クラスが付く段落の数。ここに無いパターンの段落には付かない。
		$cases = array(
			'access-directions'      => 1,
			'cancellation-fee-table' => 1,
			'feature-three-rows'     => 3,
			'flow-numbered-steps'    => 6,
			'gallery-introduction'   => 1,
			'menu-guide'             => 1,
			'slider-introduction'    => 1,
			'staff-introduction'     => 2,
		);

		foreach ( $this->get_pattern_files() as $file ) {
			$slug    = basename( $file, '.php' );
			$content = WP_Block_Patterns_Registry::get_instance()->get_registered( 'vk-booking-manager/' . $slug )['content'];
			$count   = $cases[ $slug ] ?? 0;

			$this->assertSame( $count, preg_match_all( '/<!-- wp:paragraph \{"className":"vkbm-pattern-phrase"[,}]/', $content ), "{$slug}: block" );
			$this->assertSame( $count, preg_match_all( '/<p class="vkbm-pattern-phrase"[ >]/', $content ), "{$slug}: html" );
		}
	}

	/**
	 * 改行位置を整える見出し・ボタン・リストにも、クラスがブロックの追加クラスと HTML の両方で付くこと。
	 */
	public function test_phrase_blocks_have_class(): void {
		( new Block_Patterns() )->register_patterns();

		// パターンのスラッグ => クラスが付くブロックのコメントと HTML。
		$cases = array(
			'menu-guide'        => array(
				'<!-- wp:heading {"className":"vkbm-pattern-phrase"} -->' => '<h2 class="wp-block-heading vkbm-pattern-phrase">',
				'<!-- wp:button {"className":"is-vk-radius vkbm-pattern-phrase"} -->' => '<div class="wp-block-button is-vk-radius vkbm-pattern-phrase">',
			),
			'recommended-for'   => array(
				'<!-- wp:list {"className":"vkbm-pattern-phrase"} -->' => '<ul class="wp-block-list vkbm-pattern-phrase">',
			),
			'usage-guide'       => array(
				'<!-- wp:list {"className":"vkbm-pattern-phrase"} -->' => '<ul class="wp-block-list vkbm-pattern-phrase">',
			),
			'access-directions' => array(
				'<!-- wp:list {"ordered":true,"className":"vkbm-pattern-phrase"} -->' => '<ol class="wp-block-list vkbm-pattern-phrase">',
			),
		);

		foreach ( $cases as $slug => $blocks ) {
			$content = WP_Block_Patterns_Registry::get_instance()->get_registered( 'vk-booking-manager/' . $slug )['content'];
			foreach ( $blocks as $comment => $html ) {
				$this->assertSame( 1, substr_count( $content, $comment ), "{$slug}: {$comment}" );
				$this->assertSame( 1, substr_count( $content, $html ), "{$slug}: {$html}" );
			}
		}

		// 含まれるもの／含まれないものは、2 つのリストの両方に付く。
		$content = WP_Block_Patterns_Registry::get_instance()->get_registered( 'vk-booking-manager/included-and-not-included' )['content'];
		$this->assertSame( 2, substr_count( $content, '<!-- wp:list {"className":"vkbm-pattern-phrase"} -->' ) );
		$this->assertSame( 2, substr_count( $content, '<ul class="wp-block-list vkbm-pattern-phrase">' ) );
	}

	/**
	 * パターン用の CSS が、公開画面では表・カラム・段落・リストのブロックの描画で、編集画面ではエディターのアセットとして読み込まれること。
	 */
	public function test_register_block_styles(): void {
		$handle = Block_Patterns::STYLE_HANDLE;
		// 先に動いたテストが段落を描画していると読み込み済みのまま残るため、解除してから確かめる。
		wp_dequeue_style( $handle );

		// 公開画面: 使うブロックの CSS だけを読む設定にして、表ブロックを描画したときだけ読み込む。
		add_filter( 'should_load_block_assets_on_demand', '__return_true' );
		add_filter( 'should_load_separate_core_block_assets', '__return_true' );
		( new Block_Patterns() )->register_block_styles();

		do_blocks( '<!-- wp:heading --><h2 class="wp-block-heading">a</h2><!-- /wp:heading -->' );
		$this->assertFalse( wp_style_is( $handle, 'enqueued' ) );

		do_blocks( '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>a</td></tr></tbody></table></figure><!-- /wp:table -->' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );
		$this->assertStringEndsWith( 'build/assets/css/vkbm-block-patterns.min.css', wp_styles()->registered[ $handle ]->src );

		// カラムブロックの描画だけでも読み込む。
		wp_dequeue_style( $handle );
		do_blocks( '<!-- wp:columns --><div class="wp-block-columns"></div><!-- /wp:columns -->' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );

		// 段落ブロックの描画だけでも読み込む（表もカラムも無いページの説明の段落にも当てるため）。
		wp_dequeue_style( $handle );
		do_blocks( '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );

		// リストブロックの描画だけでも読み込む（recommended-for だけを入れたページの項目にも当てるため）。
		wp_dequeue_style( $handle );
		do_blocks( '<!-- wp:list --><ul class="wp-block-list"></ul><!-- /wp:list -->' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );

		// 編集画面: enqueue_block_assets で読み込む。
		wp_dequeue_style( $handle );
		wp_deregister_style( $handle );
		remove_all_filters( 'should_load_block_assets_on_demand' );
		add_filter( 'should_load_block_assets_on_demand', '__return_false' );
		remove_all_actions( 'enqueue_block_assets' );
		( new Block_Patterns() )->register_block_styles();
		do_action( 'enqueue_block_assets' );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );

		wp_dequeue_style( $handle );
		wp_deregister_style( $handle );
	}

	/**
	 * CSS の元ファイルが専用クラスだけに指定を当て、ビルド対象になっていること。
	 */
	public function test_block_pattern_style_source(): void {
		$root = dirname( __DIR__, 3 );
		$scss = file_get_contents( $root . '/assets/scss/block-patterns.scss' );

		$this->assertMatchesRegularExpression( '/\.wp-block-table\.vkbm-pattern-overview-table th,\s*\.wp-block-table\.vkbm-pattern-table th \{\s*word-break: keep-all;\s*\}/', $scss );
		// 表の内容は、語の途中で折り返さない。
		$this->assertMatchesRegularExpression( '/\.wp-block-table\.vkbm-pattern-table td \{\s*line-break: strict;\s*word-break: auto-phrase;\s*text-wrap: pretty;\s*\}/', $scss );
		// 列の多い表は、幅を確保して横スクロールにする。
		$this->assertMatchesRegularExpression( '/\.wp-block-table\.vkbm-pattern-wide-table table \{\s*min-width: 30em;\s*\}/', $scss );
		$this->assertMatchesRegularExpression( '/@media \(min-width: 782px\) \{\s*\.wp-block-columns\.vkbm-pattern-columns-reverse \{\s*flex-direction: row-reverse;/', $scss );
		$this->assertMatchesRegularExpression( '/p\.vkbm-pattern-phrase,\s*h2\.vkbm-pattern-phrase,\s*ul\.vkbm-pattern-phrase,\s*\.wp-block-button\.vkbm-pattern-phrase \{\s*line-break: strict;\s*word-break: auto-phrase;\s*text-wrap: pretty;\s*text-box: normal;\s*\}/', $scss );
		// 見出し・項目・ボタンの balance は、同じ詳細度の上の指定より後ろに置く。
		$this->assertMatchesRegularExpression( '/text-box: normal;\s*\}.*?h2\.vkbm-pattern-phrase,\s*ul\.vkbm-pattern-phrase,\s*\.wp-block-button\.vkbm-pattern-phrase \{\s*text-wrap: balance;\s*\}/s', $scss );
		// ボタンの a には word-break が継承されないため、直接指定する。
		$this->assertMatchesRegularExpression( '/\.wp-block-button\.vkbm-pattern-phrase \.wp-block-button__link \{\s*word-break: auto-phrase;\s*\}/', $scss );
		// 無料版の配布物には bin/ が無い。
		if ( file_exists( $root . '/bin/build-css-bundles.js' ) ) {
			$this->assertStringContainsString( "'vkbm-block-patterns.min.css': [ 'block-patterns.scss' ]", file_get_contents( $root . '/bin/build-css-bundles.js' ) );
		}
	}

	/**
	 * 見出しの直後にカラム・表・開閉式があれば、決まりの上の余白が指定されていることを確かめる（入れ子の中も対象）。
	 *
	 * @param array<int,array<string,mixed>> $blocks 同じ階層に並ぶブロック。
	 * @param string                         $slug   パターンのスラッグ。
	 */
	private function assert_margin_after_heading( array $blocks, string $slug ): void {
		$margins  = array(
			'core/columns'   => 'var:preset|spacing|50',
			'core/table'     => 'var:preset|spacing|50',
			'core/accordion' => 'var:preset|spacing|40',
		);
		$previous = '';

		foreach ( $blocks as $block ) {
			// ブロックの間の改行は飛ばす。
			if ( null === $block['blockName'] ) {
				continue;
			}
			if ( 'core/heading' === $previous && isset( $margins[ $block['blockName'] ] ) ) {
				$this->assertSame( $margins[ $block['blockName'] ], $block['attrs']['style']['spacing']['margin']['top'] ?? '', "{$slug}: {$block['blockName']}" );
			}
			$previous = $block['blockName'];
			$this->assert_margin_after_heading( $block['innerBlocks'], $slug );
		}
	}

	/**
	 * 組どうしの余白と、組の中の段落の余白を確かめる（入れ子の中も対象）。
	 *
	 * @param array<int,array<string,mixed>> $blocks 同じ階層に並ぶブロック。
	 * @param string                         $slug   パターンのスラッグ。
	 */
	private function assert_group_spacing( array $blocks, string $slug ): void {
		$too_wide = '/spacing\|(70|80)$/';
		$previous = '';

		foreach ( $blocks as $block ) {
			// ブロックの間の改行は飛ばす。
			if ( null === $block['blockName'] ) {
				continue;
			}

			$spacing = $block['attrs']['style']['spacing'] ?? array();
			if ( 'core/columns' === $block['blockName'] ) {
				$this->assertDoesNotMatchRegularExpression( $too_wide, $spacing['blockGap']['top'] ?? '', "{$slug}: blockGap" );
				// 段を続けて並べる場合は、2 段目以降の上の余白が段どうしの間隔になる。
				if ( 'core/columns' === $previous ) {
					$this->assertDoesNotMatchRegularExpression( $too_wide, $spacing['margin']['top'] ?? '', "{$slug}: margin" );
				}
			}

			// 背景の無いカラムで見出し（h3）の下に置く説明の段落は、上の余白を詰める。
			if ( 'core/column' === $block['blockName'] && false === strpos( $block['innerHTML'], 'has-background' )
				&& false !== strpos( serialize_blocks( $block['innerBlocks'] ), '<h3' ) ) {
				foreach ( $this->find_blocks( $block['innerBlocks'], 'core/paragraph' ) as $paragraph ) {
					if ( 'vkbm-pattern-phrase' === ( $paragraph['attrs']['className'] ?? '' ) ) {
						$this->assertSame( 'var:preset|spacing|30', $paragraph['attrs']['style']['spacing']['margin']['top'] ?? '', "{$slug}: paragraph" );
					}
				}
			}

			$previous = $block['blockName'];
			$this->assert_group_spacing( $block['innerBlocks'], $slug );
		}
	}

	/**
	 * 登録されたパターンの本文を、wp:pattern の参照を展開したブロックの配列にする。
	 *
	 * @param string $slug パターンのスラッグ。
	 * @return array<int,array<string,mixed>> ブロックの配列。
	 */
	private function get_resolved_blocks( string $slug ): array {
		$content = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug )['content'];
		return resolve_pattern_blocks( parse_blocks( $content ) );
	}

	/**
	 * 入れ子を含めて、指定した名前のブロックを集める。
	 *
	 * @param array<int,array<string,mixed>> $blocks ブロックの配列。
	 * @param string                         $name   ブロック名。
	 * @return array<int,array<string,mixed>> 見つかったブロック。
	 */
	private function find_blocks( array $blocks, string $name ): array {
		$found = array();
		foreach ( $blocks as $block ) {
			if ( $name === $block['blockName'] ) {
				$found[] = $block;
			}
			$found = array_merge( $found, $this->find_blocks( $block['innerBlocks'], $name ) );
		}
		return $found;
	}

	/**
	 * VK Blocks のブロック名の登録と解除を切り替える。
	 *
	 * @param bool $available true で登録し、false で解除する。
	 */
	private function set_vk_blocks_available( bool $available ): void {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( self::VK_BLOCKS as $name ) {
			if ( $registry->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
			if ( $available ) {
				register_block_type( $name );
			}
		}
	}

	/**
	 * クラスファイルを除いた、src/patterns/ のパターンファイルを返す。
	 *
	 * @return string[] ファイルの絶対パス。
	 */
	private function get_pattern_files(): array {
		return array_values( preg_grep( '#/class-[^/]+$#', glob( dirname( __DIR__, 3 ) . '/src/patterns/*.php' ), PREG_GREP_INVERT ) );
	}

	/**
	 * カンマ区切りの項目を配列にする。
	 *
	 * @param string $value 先頭コメントの値。
	 * @return string[] 前後の空白を除いた値。
	 */
	private function split( string $value ): array {
		return array_map( 'trim', explode( ',', $value ) );
	}

	/**
	 * どのブロックにも属さない、空白以外の HTML を返す。
	 *
	 * @param array<int,array<string,mixed>> $blocks parse_blocks() の結果。
	 * @return string[] 取り残された HTML。
	 */
	private function get_stray_html( array $blocks ): array {
		$stray = array();
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] && '' !== trim( $block['innerHTML'] ) ) {
				$stray[] = $block['innerHTML'];
			}
		}
		return $stray;
	}
}
