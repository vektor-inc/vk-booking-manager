<?php
/**
 * 規約リンクの描画を検証する。
 *
 * @package VKBookingManager
 */

use VKBookingManager\Blocks\Policy_Links_Block;
use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Common\Privacy_Policy_Url;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\REST\Provider_Settings_Controller;
use VKBookingManager\Multilingual\Multilingual_Labels;

/** 規約リンクの境界条件。 */
class Test_Policy_Links_Block extends WP_UnitTestCase {
	/**
	 * テスト中に言語を切り替えたか。
	 *
	 * @var bool
	 */
	private bool $switched_locale = false;

	/**
	 * テスト中に切り替えた言語を元に戻す。
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		// 失敗したテストでも他のテストに言語が残らないよう、tearDown で戻す。
		if ( $this->switched_locale ) {
			restore_previous_locale();
			unload_textdomain( 'vk-booking-manager', true );
			$this->switched_locale = false;
		}
		parent::tearDown();
	}

	/**
	 * 本番の描画時と同じく「描画中のブロック情報」を設定してから描画する。
	 *
	 * render_block() を直接呼ぶと、get_block_wrapper_attributes() が前提とする
	 * WP_Block_Supports::$block_to_render が未設定のままになり、コア側で警告が出る。
	 *
	 * @param Policy_Links_Block $block      描画するブロック。
	 * @param array              $attributes ブロックの属性。
	 * @return string ブロックのHTML。
	 */
	private function render( Policy_Links_Block $block, array $attributes ): string {
		$previous_block_to_render = WP_Block_Supports::$block_to_render;
		try {
			WP_Block_Supports::$block_to_render = array(
				'blockName' => 'vk-booking-manager/policy-links',
				'attrs'     => $attributes,
			);
			return $block->render_block( $attributes );
		} finally {
			WP_Block_Supports::$block_to_render = $previous_block_to_render;
		}
	}

	/**
	 * 設定・属性ごとの公開HTMLを検証する。
	 *
	 * @param array $case 公開方法と期待値。
	 * @dataProvider render_block_provider
	 * @return void
	 */
	public function test_render_block( array $case ): void {

		$repository = new Settings_Repository( 'vkbm_policy_test' );
		$block      = new Policy_Links_Block( $repository );
		$settings   = array(
			'provider_cancellation_policy'    => '',
			'provider_terms_of_service'       => '',
			'provider_privacy_policy_mode'    => $case['mode'],
			'provider_privacy_policy_url'     => $case['url'],
			'provider_privacy_policy_content' => $case['content'],
		);
		update_option( 'vkbm_policy_test', $settings );
		$actual = $this->render( $block, array() );
		if ( '' === $case['expected'] ) {
			$this->assertSame( '', $actual );
		} else {
			$this->assertStringContainsString( $case['expected'], $actual );
		}
		if ( 'url' === $case['mode'] && str_starts_with( trim( $case['url'] ), 'http' ) ) {
			$accessible_label = sprintf( __( '%s (opens in a new tab)', 'vk-booking-manager' ), __( 'Privacy policy', 'vk-booking-manager' ) );
			$this->assertStringContainsString( 'aria-label="' . esc_attr( $accessible_label ) . '"', $actual );
		}
		$this->assertSame( $case['count'], substr_count( $actual, '<dialog ' ) );
		if ( $case['count'] > 0 || '' !== $case['expected'] ) {
			$this->assertStringContainsString( '<ul class="vkbm-policy-links__list"><li class="vkbm-policy-links__item">', $actual );
			$this->assertStringContainsString( '</ul>', $actual );
			$dialog_start = strpos( $actual, '<dialog ' );
			$this->assertLessThan( false === $dialog_start ? strlen( $actual ) : $dialog_start, strpos( $actual, '</ul>' ) );
		}
		$this->assertSame( '', $this->render( $block, array( 'showPrivacyPolicy' => false ) ) );
		$footer = Provider_Settings_Controller::build_footer_data( $repository->get_settings() );
		if ( 'content' === $case['mode'] ) {
			$this->assertSame( trim( $case['content'] ), $footer['privacy_policy']['content'] );
		}
		delete_option( 'vkbm_policy_test' );
	}

	/**
	 * 公開方法ごとの条件を提供する。
	 *
	 * @return array テスト条件。
	 */
	public function render_block_provider(): array {
		$cases = array(
			'relative URL'      => array(
				'mode'     => 'url',
				'url'      => '/privacy',
				'content'  => '',
				'expected' => '',
				'count'    => 0,
			),
			'trimmed mode'      => array(
				'mode'     => ' content ',
				'url'      => '',
				'content'  => ' 本文 ',
				'expected' => '>本文</div>',
				'count'    => 1,
			),
			'hidden policy'     => array(
				'mode'     => 'none',
				'url'      => '',
				'content'  => '本文',
				'expected' => '',
				'count'    => 0,
			),
			'trimmed HTTPS URL' => array(
				'mode'     => 'url',
				'url'      => ' https://example.com/privacy ',
				'content'  => '本文',
				'expected' => 'href="https://example.com/privacy"',
				'count'    => 0,
			),
			'HTTP URL'          => array(
				'mode'     => 'url',
				'url'      => 'http://example.com/',
				'content'  => '',
				'expected' => 'href="http://example.com/"',
				'count'    => 0,
			),
			'FTP URL'           => array(
				'mode'     => 'url',
				'url'      => 'ftp://example.com/',
				'content'  => '本文',
				'expected' => '',
				'count'    => 0,
			),
			'script URL'        => array(
				'mode'     => 'url',
				'url'      => 'javascript:alert(1)',
				'content'  => '',
				'expected' => '',
				'count'    => 0,
			),
			'trimmed text'      => array(
				'mode'     => 'content',
				'url'      => '',
				'content'  => " \n本文\n ",
				'expected' => '>本文</div>',
				'count'    => 1,
			),
			'blank text'        => array(
				'mode'     => 'content',
				'url'      => '',
				'content'  => " \n ",
				'expected' => '',
				'count'    => 0,
			),
			'escaped text'      => array(
				'mode'     => 'content',
				'url'      => '',
				'content'  => '<b>本文</b>',
				'expected' => '&lt;b&gt;本文&lt;/b&gt;',
				'count'    => 1,
			),
			'invalid mode'      => array(
				'mode'     => 'invalid',
				'url'      => '',
				'content'  => '本文',
				'expected' => '',
				'count'    => 0,
			),
		);
		return array_map(
			static function ( array $case ): array {
				return array( $case );
			},
			$cases
		);
	}

	/**
	 * 本文・表示属性・IDの重複を検証する。
	 *
	 * @return void
	 */
	public function test_render_block_content(): void {
		$repository = new Settings_Repository( 'vkbm_policy_test' );
		$block      = new Policy_Links_Block( $repository );
		// 本文の有無・表示スイッチと複数ブロックのIDを検証する。
		update_option(
			'vkbm_policy_test',
			array(
				'provider_cancellation_policy' => ' キャンセル本文 ',
				'provider_terms_of_service'    => '<i>規約本文</i>',
				'provider_privacy_policy_mode' => 'none',
			)
		);
		$this->assertStringContainsString( '> キャンセル本文 </div>', $this->render( $block, array() ) );
		$this->assertStringContainsString( '&lt;i&gt;規約本文&lt;/i&gt;', $this->render( $block, array() ) );
		$this->assertSame(
			'',
			$this->render(
				$block,
				array(
					'showCancellationPolicy' => false,
					'showTermsOfService'     => false,
				)
			)
		);
		$html = $this->render( $block, array() ) . $this->render( $block, array() );
		preg_match_all( '/<dialog[^>]+id="([^"]+)"/', $html, $ids );
		$this->assertCount( 4, array_unique( $ids[1] ) );
		// すべての本文がキーボードで選べて、対応する見出しを読み上げ名に使う。
		preg_match_all( '/<div class="vkbm-policy-links__body" role="region" tabindex="0" aria-labelledby="([^"]+)">/', $html, $body_labels );
		$this->assertCount( 4, $body_labels[1] );
		foreach ( $ids[1] as $index => $id ) {
			$this->assertSame( $id . '-title', $body_labels[1][ $index ] );
			$this->assertStringContainsString( '<h2 id="' . esc_attr( $id . '-title' ) . '">', $html );
		}
		delete_option( 'vkbm_policy_test' );
	}

	/**
	 * 固定ページの公開状態と共通フッターのリンク先を一致させる。
	 *
	 * @return void
	 */
	public function test_render_block_privacy_page(): void {
		$page_id    = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$repository = new Settings_Repository( 'vkbm_policy_test' );
		$block      = new Policy_Links_Block( $repository );
		$settings   = array(
			'provider_cancellation_policy'    => '',
			'provider_terms_of_service'       => '',
			'provider_privacy_policy_mode'    => 'url',
			'provider_privacy_policy_page_id' => $page_id,
			'provider_privacy_policy_url'     => 'https://example.com/old',
		);
		foreach ( array( 'publish', 'private', 'trash' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $page_id,
					'post_status' => $status,
				)
			);
			update_option( 'vkbm_policy_test', $settings );
			$footer = Provider_Settings_Controller::build_footer_data( $repository->get_settings() );
			$actual = $this->render( $block, array() );
			if ( 'publish' === $status ) {
				$this->assertSame( get_permalink( $page_id ), $footer['privacy_policy']['url'] );
				$this->assertStringContainsString( 'href="' . esc_url( $footer['privacy_policy']['url'] ) . '"', $actual );
				$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $actual );
			} else {
				$this->assertSame( '', $footer['privacy_policy']['url'] );
				$this->assertSame( '', $actual );
			}
		}
	}

	/**
	 * 多言語設定の本文と予約画面の解決結果を一致させる。
	 *
	 * @return void
	 */
	public function test_render_block_multilingual_cancellation(): void {
		update_option(
			'vkbm_policy_test',
			array(
				'provider_cancellation_policy' => '基本の本文',
				'provider_terms_of_service'    => '',
			)
		);
		update_option( Multilingual_Labels::OPTION_KEY, array( 'en_US' => array( 'provider_cancellation_policy' => 'English policy <b>text</b>' ) ) );
		$this->switched_locale = switch_to_locale( 'en_US' );
		$repository            = new Settings_Repository( 'vkbm_policy_test' );
		$expected              = Multilingual_Labels::resolve_text( 'provider_cancellation_policy', (string) $repository->get_settings()['provider_cancellation_policy'] );
		$actual                = $this->render( new Policy_Links_Block( $repository ), array() );
		$this->assertStringContainsString( esc_html( $expected ), $actual );
		$this->assertStringNotContainsString( '<b>', $actual );
		$this->assertStringNotContainsString( '基本の本文', $actual );
	}

	/**
	 * 配列の設定を本文として出力しない。
	 *
	 * @return void
	 */
	public function test_render_block_non_scalar(): void {
		update_option(
			'vkbm_policy_test',
			array(
				'provider_cancellation_policy' => array( 'bad' ),
				'provider_terms_of_service'    => array( 'bad' ),
			)
		);
		$block = new Policy_Links_Block( new Settings_Repository( 'vkbm_policy_test' ) );
		$this->assertSame( '', $this->render( $block, array() ) );
	}

	/**
	 * 呼び出し元のエスケープに依存せずURLを安全に出力する。
	 *
	 * @return void
	 */
	public function test_render_link(): void {
		$block  = new Policy_Links_Block( new Settings_Repository( 'vkbm_policy_test' ) );
		$method = new ReflectionMethod( Policy_Links_Block::class, 'render_link' );
		$method->setAccessible( true );
		$cases = array(
			array(
				'test_condition_name' => 'HTTPSのクエリ文字列をエスケープする',
				'url'                 => 'https://example.com/?a=1&b=2',
				'expected'            => 'href="https://example.com/?a=1&#038;b=2"',
			),
			array(
				'test_condition_name' => 'HTTPの引用符をエスケープする',
				'url'                 => "http://example.com/?q='test'",
				'expected'            => 'href="http://example.com/?q=&#039;test&#039;"',
			),
			array(
				'test_condition_name' => '許可しないプロトコルを出力しない',
				'url'                 => 'javascript:alert(1)',
				'expected'            => 'href=""',
			),
		);
		foreach ( $cases as $case ) {
			$actual = $method->invoke( $block, 'Privacy policy', $case['url'], '' );
			$this->assertStringContainsString( $case['expected'], $actual, $case['test_condition_name'] );
		}
	}

	/**
	 * REST API 経由の描画で、権限と空状態の案内を検証する。
	 *
	 * @return void
	 */
	public function test_render_block_empty_rest(): void {
		// REST_REQUEST 定数は他テストに残るため定義せず、判定メソッドだけを差し替える。
		// 別プロセス実行（@runInSeparateProcess）はテスト設定の定数を再定義して警告になるため使わない。
		$block = new class( new Settings_Repository( 'vkbm_policy_test' ) ) extends Policy_Links_Block {
			/**
			 * 常に REST API 経由として扱う。
			 *
			 * @return bool
			 */
			protected function is_rest_request(): bool {
				return true;
			}
		};
		// 文言の検証は英語（原文）で行う。CI はサイトの言語を日本語にしてから実行するため。
		$this->switched_locale = switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		update_option( 'vkbm_policy_test', array( 'provider_cancellation_policy' => '本文' ) );
		$off = array(
			'showCancellationPolicy' => false,
			'showTermsOfService'     => false,
			'showPrivacyPolicy'      => false,
		);
		// 匿名・購読者には案内を公開しない。
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->render( $block, $off ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', $this->render( $block, $off ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$actual = $this->render( $block, $off );
		$this->assertStringContainsString( 'class="vkbm-alert vkbm-alert__info vkbm-policy-links__notice"', $actual );
		$this->assertStringContainsString( '<div class="vkbm-policy-links__notice-item"><p>Enable the policies you want to display.</p></div>', $actual );
		$this->assertStringContainsString( 'Enable the policies you want to display.', $actual );
		$this->assertStringNotContainsString( 'Empty policies:', $actual );
		$this->assertStringNotContainsString( '<a ', $actual );
		// オンにした項目だけを設定不足の案内に含める。
		update_option(
			'vkbm_policy_test',
			array(
				'provider_cancellation_policy' => '',
				'provider_terms_of_service'    => '',
				'provider_privacy_policy_mode' => 'none',
			)
		);
		$cases = array(
			array(
				'test_condition_name' => 'BM設定権限ありなら設定リンクを表示する',
				'can_manage'          => true,
				'expected'            => 'Set policy text or URLs in BM Settings.',
				'absent'              => 'Ask the site administrator to configure policy text or URLs.',
			),
			array(
				'test_condition_name' => '投稿編集権限だけなら管理者への依頼を案内する',
				'can_manage'          => false,
				'expected'            => 'Ask the site administrator to configure policy text or URLs.',
				'absent'              => 'Set policy text or URLs in BM Settings.',
			),
		);
		foreach ( $cases as $case ) {
			// 同じ投稿編集者の設定権限だけを切り替える。
			$user = wp_get_current_user();
			$user->add_cap( Capabilities::MANAGE_PROVIDER_SETTINGS, $case['can_manage'] );
			$actual = $this->render(
				$block,
				array(
					'showTermsOfService' => false,
					'showPrivacyPolicy'  => false,
				)
			);
			$this->assertStringContainsString( 'Empty policies:', $actual, $case['test_condition_name'] );
			$this->assertStringContainsString( 'Cancellation policy', $actual, $case['test_condition_name'] );
			$this->assertStringNotContainsString( 'System Terms of Use', $actual );
			$this->assertStringNotContainsString( 'Privacy policy', $actual );
			$this->assertStringContainsString( $case['expected'], $actual, $case['test_condition_name'] );
			$this->assertStringContainsString( 'class="vkbm-alert vkbm-alert__info vkbm-policy-links__notice"', $actual );
			$this->assertStringContainsString( '<div class="vkbm-policy-links__notice-item"><p>Empty policies: Cancellation policy</p>', $actual );
			$this->assertStringNotContainsString( $case['absent'], $actual, $case['test_condition_name'] );
			if ( $case['can_manage'] ) {
				$this->assertStringContainsString( 'tab=consent', $actual );
				$label = 'Configure terms and policies in BM Settings';
				$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer" aria-label="' . $label . ' (opens in a new tab)"', $actual );
			} else {
				$this->assertStringNotContainsString( '<a ', $actual );
				$this->assertStringNotContainsString( 'vkbm-provider-settings', $actual );
			}
			// 全項目オフなら、設定権限に関係なく表示スイッチだけを案内する。
			$actual = $this->render( $block, $off );
			$this->assertStringContainsString( 'Enable the policies you want to display.', $actual );
			$this->assertStringNotContainsString( 'Empty policies:', $actual );
			$this->assertStringNotContainsString( '<a ', $actual );
			$this->assertStringNotContainsString( 'site administrator', $actual );
		}
		// 未入力と指定方法の案内はそれぞれ独立した項目にする。
		$actual = $this->render( $block, array( 'showTermsOfService' => false ) );
		$this->assertSame( 2, substr_count( $actual, '<div class="vkbm-policy-links__notice-item">' ) );
		$this->assertMatchesRegularExpression( '/<div class="vkbm-policy-links__notice-item"><p>Empty policies: Cancellation policy<\/p>.*?<\/div><div class="vkbm-policy-links__notice-item"><p>No privacy policy method/s', $actual );
		delete_option( 'vkbm_policy_test' );
		wp_set_current_user( 0 );
	}

	/**
	 * 編集権限があっても公開ページには空案内を出さない。
	 *
	 * @return void
	 */
	public function test_render_block_empty_frontend(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		update_option(
			'vkbm_policy_test',
			array(
				'provider_cancellation_policy' => '',
				'provider_terms_of_service'    => '',
				'provider_privacy_policy_mode' => 'none',
			)
		);
		$block = new Policy_Links_Block( new Settings_Repository( 'vkbm_policy_test' ) );
		$this->assertSame( '', $this->render( $block, array() ) );
	}

	/**
	 * 一部だけ表示できないとき、編集画面には理由を添え、公開画面には出さない。
	 *
	 * @return void
	 */
	public function test_render_block_partial_notice(): void {
		$repository = new Settings_Repository( 'vkbm_policy_test' );
		$editor_block = new class( $repository ) extends Policy_Links_Block {
			/** @return bool 編集画面として描画する。 */
			protected function is_rest_request(): bool {
				return true;
			}
		};
		$this->switched_locale = switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		update_option( 'vkbm_policy_test', array( 'provider_cancellation_policy' => '本文', 'provider_terms_of_service' => '', 'provider_privacy_policy_mode' => 'content', 'provider_privacy_policy_content' => '' ) );
		$attributes = array( 'showTermsOfService' => false );
		$editor_html = $this->render( $editor_block, $attributes );
		$this->assertStringContainsString( '<ul class="vkbm-policy-links__list">', $editor_html );
		$this->assertStringContainsString( 'Cancellation policy', $editor_html );
		$this->assertStringContainsString( 'Empty policies: Privacy policy', $editor_html );
		$public_html = $this->render( new Policy_Links_Block( $repository ), $attributes );
		$this->assertStringContainsString( 'Cancellation policy', $public_html );
		$this->assertStringNotContainsString( 'Empty policies:', $public_html );
		wp_set_current_user( 0 );
	}

	/**
	 * プライバシーの非表示・使えない固定ページ・未入力を区別する。
	 *
	 * @return void
	 */
	public function test_render_block_privacy_notice_reasons(): void {
		$repository = new Settings_Repository( 'vkbm_policy_test' );
		$block = new class( $repository ) extends Policy_Links_Block {
			/** @return bool 編集画面として描画する。 */
			protected function is_rest_request(): bool {
				return true;
			}
		};
		$this->switched_locale = switch_to_locale( 'en_US' );
		unload_textdomain( 'vk-booking-manager', true );
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Privacy Test' ) );
		$user = wp_get_current_user();
		$user->add_cap( Capabilities::MANAGE_PROVIDER_SETTINGS, true );
		$cases = array(
			array( 'mode' => 'none', 'page_id' => 0, 'status' => '', 'content' => '', 'expected' => 'No privacy policy method has been selected in BM Settings (still set to "please select").', 'absent' => 'Empty policies:' ),
			array( 'mode' => 'url', 'page_id' => $page_id, 'status' => 'private', 'content' => '', 'expected' => 'is not published.', 'absent' => 'Empty policies:' ),
			array( 'mode' => 'url', 'page_id' => $page_id, 'status' => 'trash', 'content' => '', 'expected' => 'is in the trash.', 'absent' => 'Empty policies:' ),
			array( 'mode' => 'content', 'page_id' => 0, 'status' => '', 'content' => '', 'expected' => 'Empty policies: Privacy policy', 'absent' => 'still set to "please select"' ),
		);
		foreach ( $cases as $case ) {
			if ( $case['status'] ) {
				wp_update_post( array( 'ID' => $page_id, 'post_status' => $case['status'] ) );
			}
			update_option( 'vkbm_policy_test', array( 'provider_privacy_policy_mode' => $case['mode'], 'provider_privacy_policy_page_id' => $case['page_id'], 'provider_privacy_policy_content' => $case['content'] ) );
			$actual = $this->render( $block, array( 'showCancellationPolicy' => false, 'showTermsOfService' => false ) );
			$this->assertStringContainsString( esc_html( $case['expected'] ), $actual );
			$this->assertStringNotContainsString( esc_html( $case['absent'] ), $actual );
			if ( 'none' === $case['mode'] ) {
				$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer" aria-label="Configure terms and policies in BM Settings (opens in a new tab)"', $actual );
			}
			if ( 'url' === $case['mode'] ) {
				$problem = Privacy_Policy_Url::get_problem( $repository->get_settings() );
				$action  = Privacy_Policy_Url::get_problem_action( $problem );
				$this->assertStringContainsString( Privacy_Policy_Url::build_problem_message( $problem ), $actual );
				$this->assertStringContainsString( 'Privacy Test', $actual );
				$this->assertStringContainsString( esc_url( $action['url'] ), $actual );
				$this->assertStringContainsString( 'target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $action['label'] . ' (opens in a new tab)' ) . '"', $actual );
			}
		}
		// BM設定権限がない編集者には固定ページの情報も設定リンクも出さない。
		$user->add_cap( Capabilities::MANAGE_PROVIDER_SETTINGS, false );
		foreach ( array( 'private', 'trash' ) as $status ) {
			wp_update_post( array( 'ID' => $page_id, 'post_status' => $status ) );
			update_option( 'vkbm_policy_test', array( 'provider_privacy_policy_mode' => 'url', 'provider_privacy_policy_page_id' => $page_id ) );
			$actual = $this->render( $block, array( 'showCancellationPolicy' => false, 'showTermsOfService' => false ) );
			$this->assertStringContainsString( 'Ask the site administrator to select the privacy policy page again in BM Settings.', $actual, $status );
			$this->assertStringNotContainsString( 'Privacy Test', $actual, $status );
			$this->assertStringNotContainsString( '<a ', $actual, $status );
			$this->assertStringNotContainsString( 'vkbm-provider-settings', $actual, $status );
		}
		update_option( 'vkbm_policy_test', array( 'provider_privacy_policy_mode' => 'none' ) );
		$actual = $this->render( $block, array( 'showCancellationPolicy' => false, 'showTermsOfService' => false ) );
		$this->assertStringContainsString( 'Ask the site administrator to select a privacy policy method in BM Settings.', $actual );
		$this->assertStringNotContainsString( '<a ', $actual );
		wp_set_current_user( 0 );
	}

	/**
	 * 新ブロックの翻訳JSONを探索できることを検証する。
	 *
	 * @return void
	 */
	public function test_filter_script_translation_file(): void {
		$locale_filter = static function (): string {
			return 'ja';
		};
		add_filter( 'locale', $locale_filter );
		try {
			foreach ( array( 'policy-links' ) as $slug ) {
				$handle = 'vk-booking-manager-' . $slug . '-editor-script';
				$actual = vkbm_plugin()->filter_script_translation_file( '/missing/translation.json', $handle, 'vk-booking-manager' );
				$this->assertFileExists( $actual, $slug );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- ローカルの翻訳生成物を検証する。
				$this->assertStringContainsString( '/' . $slug . '/', json_decode( file_get_contents( $actual ), true )['source'] );
			}
			$this->assertFileExists( vkbm_plugin()->filter_script_translation_file( false, 'vk-booking-manager-policy-links-editor-script', 'vk-booking-manager' ) );
			$this->assertSame( '/missing/translation.json', vkbm_plugin()->filter_script_translation_file( '/missing/translation.json', 'other-editor-script', 'other' ) );
		} finally {
			remove_filter( 'locale', $locale_filter );
		}
	}

	/**
	 * ブロックの保存仕様と登録を検証する。
	 *
	 * @return void
	 */
	public function test_register_block(): void {
		// ブロックは build/ の block.json から登録する。CI はビルドせずに PHPUnit を動かすため登録されない。
		if ( ! file_exists( VKBM_PLUGIN_DIR_PATH . 'build/blocks/policy-links/block.json' ) ) {
			$this->markTestSkipped( 'ビルド済みの block.json が無い環境ではブロックが登録されないためスキップする。' );
		}
		$block = WP_Block_Type_Registry::get_instance()->get_registered( 'vk-booking-manager/policy-links' );
		$this->assertNotNull( $block );
		foreach ( array( 'showCancellationPolicy', 'showTermsOfService', 'showPrivacyPolicy' ) as $key ) {
			$this->assertSame(
				array(
					'type'    => 'boolean',
					'default' => true,
				),
				$block->attributes[ $key ]
			);
		}
		$this->assertNotEmpty( $block->view_script_handles );
	}
}
