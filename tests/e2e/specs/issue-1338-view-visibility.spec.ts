// @category 予約画面・ブロック表示
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpEvalPhp } from '../utils/helpers';
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { configureProviderSettings } from '../utils/setup';

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8889';
let pageId = 0;
let menuId = 0;
let originalLocale = '';
let restoreProviderSettings: ( () => void ) | undefined;

async function waitForScrollToSettle( page: import('@playwright/test').Page ) {
	// smooth スクロールの途中を合格にせず、連続した描画で位置が安定するまで待つ。
	await page.evaluate(
		() =>
			new Promise< void >( ( resolve ) => {
				let lastY = window.scrollY;
				let stableFrames = 0;
				const check = () => {
					const currentY = window.scrollY;
					stableFrames =
						Math.abs( currentY - lastY ) < 0.5
							? stableFrames + 1
							: 0;
					lastY = currentY;
					if ( stableFrames >= 10 ) {
						resolve();
					} else {
						window.requestAnimationFrame( check );
					}
				};
				window.requestAnimationFrame( check );
			} )
	);
}

test.describe( '#1338 予約画面での表示', () => {
	test.beforeAll( () => {
		originalLocale = wpEvalPhp( "echo get_option( 'WPLANG', '' );" );
		wpEvalPhp( "update_option( 'WPLANG', 'ja' );" );
		restoreProviderSettings = snapshotProviderSettings();
		// 管理画面の検証中は、予約ページへのログイン画面転送を止める。
		wpEvalPhp(
			"$settings = get_option( 'vkbm_provider_settings', array() ); $settings['membership_redirect_wp_login'] = false; update_option( 'vkbm_provider_settings', $settings );"
		);
		// 予約ブロックと、画面設定・自作 CSS で隠すグループを同じページに置く。
		pageId = Number(
			wpEvalPhp( `echo wp_insert_post( array(
			'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Visibility 1338',
			'post_content' => '<!-- wp:group {"anchor":"hero-1338","vkbmHiddenViews":["booking","detail","confirm","auth","account"]} --><div id="hero-1338" class="wp-block-group"><!-- wp:paragraph --><p>Hero 1338</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:group {"className":"custom-1338"} --><div class="wp-block-group custom-1338"><!-- wp:paragraph --><p>Custom 1338</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:group {"anchor":"detail-hero-1338","vkbmHiddenViews":["booking"]} --><div id="detail-hero-1338" class="wp-block-group"><!-- wp:paragraph --><p>Detail Hero 1338</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:vk-booking-manager/reservation --><div class="wp-block-vk-booking-manager-reservation vkbm-reservation-block"></div><!-- /wp:vk-booking-manager/reservation -->'
		) );` )
		);
		menuId = Number(
			wpEvalPhp(
				`$menus = get_posts( array( 'post_type' => 'vkbm_service_menu', 'posts_per_page' => 1 ) ); echo $menus[0]->ID;`
			)
		);
	} );

	test( '詳細で表示したグループが予約画面で消えてもスクロール位置が合う', async ( {
		page,
	} ) => {
		const restoreSettings = snapshotProviderSettings();
		const originalDetailSetting = wpEvalPhp(
			`echo get_post_meta( ${ menuId }, '_vkbm_use_detail_page', true );`
		);
		try {
			// 詳細画面を同じ予約ページ内に出し、詳細だけで見えるグループを用意する。
			wpEvalPhp(
				`update_post_meta( ${ menuId }, '_vkbm_use_detail_page', '1' );`
			);
			await configureProviderSettings( {
				service_menu_detail_display_mode: 'block',
				reservation_page_url: `${ baseURL }/?page_id=${ pageId }`,
			} );
			await page.goto(
				`/?page_id=${ pageId }&menu_id=${ menuId }&vkbm_view=detail`
			);
			await page.addStyleTag( {
				content:
					'#detail-hero-1338 { min-height: 440px; } body::after { content:""; display:block; height:1400px; }',
			} );
			await expect( page.locator( 'body' ) ).toHaveClass(
				/vkbm-view-detail/
			);
			await expect( page.locator( '#detail-hero-1338' ) ).toBeVisible();
			await page
				.locator(
					'.vkbm-reservation-detail__card a.vkbm-menu-loop__button--reserve'
				)
				.click();
			await expect( page.locator( 'body' ) ).toHaveClass(
				/vkbm-view-booking/
			);
			await expect( page.locator( '#detail-hero-1338' ) ).toBeHidden();
			await waitForScrollToSettle( page );
			const bookingTop = await page
				.locator( '.vkbm-reservation-block' )
				.evaluate( ( element ) => element.getBoundingClientRect().top );
			const scrollOffset = await page
				.locator( '.vkbm-reservation-block' )
				.evaluate( ( element ) =>
					parseFloat( getComputedStyle( element ).scrollMarginTop )
				);
			console.log(
				`detail bookingTop=${ bookingTop } scrollOffset=${ scrollOffset }`
			);
			expect( Math.abs( bookingTop - scrollOffset ) ).toBeLessThan( 12 );
		} finally {
			if ( originalDetailSetting ) {
				wpEvalPhp(
					`update_post_meta( ${ menuId }, '_vkbm_use_detail_page', '${ originalDetailSetting }' );`
				);
			} else {
				wpEvalPhp(
					`delete_post_meta( ${ menuId }, '_vkbm_use_detail_page' );`
				);
			}
			restoreSettings();
		}
	} );

	test.afterAll( () => {
		if ( pageId ) {
			wpEvalPhp( `wp_delete_post( ${ pageId }, true );` );
		}
		wpEvalPhp( `update_option( 'WPLANG', '${ originalLocale }' );` );
		restoreProviderSettings?.();
	} );

	test( '一覧から予約画面への遷移と戻る・進むで既存 CSS と併用できる', async ( {
		page,
	} ) => {
		const listUrl = `${ baseURL }/?page_id=${ pageId }`;
		await page.goto( listUrl );
		await page.addStyleTag( {
			content:
				'body.vkbm-view-booking .custom-1338 { display:none; } #hero-1338 { min-height: 440px; } body::after { content:""; display:block; height:1400px; }',
		} );
		await expect( page.locator( 'body' ) ).toHaveClass( /vkbm-view-list/ );
		await expect( page.locator( '#hero-1338' ) ).toBeVisible();
		// 6種類の body クラスで、表示する画面と隠す画面を計算済みスタイルで照合する。
		for ( const view of [
			'list',
			'detail',
			'booking',
			'confirm',
			'auth',
			'account',
		] ) {
			await page.locator( 'body' ).evaluate( ( body, currentView ) => {
				body.classList.remove(
					...[
						'list',
						'detail',
						'booking',
						'confirm',
						'auth',
						'account',
					].map( ( name ) => `vkbm-view-${ name }` )
				);
				body.classList.add( `vkbm-view-${ currentView }` );
			}, view );
			await expect( page.locator( '#hero-1338' ) )[
				view === 'list' ? 'toBeVisible' : 'toBeHidden'
			]();
		}
		await page.locator( 'body' ).evaluate( ( body ) => {
			body.classList.remove( 'vkbm-view-account' );
			body.classList.add( 'vkbm-view-list' );
		} );
		const before = await page.evaluate( () => window.scrollY );
		const reserveLink = page
			.locator( '.vkbm-menu-loop__button--reserve' )
			.first();
		await reserveLink.click();
		await expect( page.locator( 'body' ) ).toHaveClass(
			/vkbm-view-booking/
		);
		await expect( page.locator( '#hero-1338' ) ).toBeHidden();
		await expect( page.locator( '.custom-1338' ) ).toBeHidden();
		const after = await page.evaluate( () => window.scrollY );
		expect( after ).toBeGreaterThanOrEqual( before );
		await waitForScrollToSettle( page );
		const bookingTop = await page
			.locator( '.vkbm-reservation-block' )
			.evaluate( ( element ) => element.getBoundingClientRect().top );
		const scrollOffset = await page
			.locator( '.vkbm-reservation-block' )
			.evaluate( ( element ) =>
				parseFloat( getComputedStyle( element ).scrollMarginTop )
			);
		console.log(
			`list bookingTop=${ bookingTop } scrollOffset=${ scrollOffset }`
		);
		expect( Math.abs( bookingTop - scrollOffset ) ).toBeLessThan( 12 );
		await page.goto( listUrl );
		await page.goto( `${ listUrl }&menu_id=${ menuId }` );
		await expect( page.locator( 'body' ) ).toHaveClass(
			/vkbm-view-booking/
		);
		await page.goBack();
		await expect( page.locator( 'body' ) ).toHaveClass( /vkbm-view-list/ );
		await expect( page.locator( '#hero-1338' ) ).toBeVisible();
		await page.goForward();
		await expect( page.locator( 'body' ) ).toHaveClass(
			/vkbm-view-booking/
		);
	} );

	test( 'エディタで画面を選んで保存し、再読込後も保持する', async ( {
		page,
	} ) => {
		await loginAsAdmin( page );
		await page.goto( `/wp-admin/post.php?post=${ pageId }&action=edit` );
		const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const selectGroup = () =>
			page.evaluate( () => {
				const data = ( window as any ).wp.data;
				const group = data
					.select( 'core/block-editor' )
					.getBlocks()
					.find( ( block: any ) => block.name === 'core/group' );
				data.dispatch( 'core/block-editor' ).selectBlock(
					group.clientId
				);
			} );
		await canvas.locator( '[data-type="core/group"]' ).first().waitFor();
		await selectGroup();
		await page.getByRole( 'button', { name: '予約画面での表示' } ).click();
		// 隠す画面が設定済みなら、見出しの VK マークが設定済みの見た目になる。
		const panelIcon = page.locator(
			'.vkbm-view-visibility-panel .vkbm-panel-icon'
		);
		await expect( panelIcon ).toBeVisible();
		await expect( panelIcon ).toHaveClass( /is-active/ );
		await page.getByRole( 'radio', { name: '画面を選ぶ' } ).check();
		// 見出しは視覚的に隠しても、チェック欄のまとまりの名前として残す。
		const screenChoices = page
			.getByRole( 'group', { name: '表示する画面' } )
			.and( page.locator( '.vkbm-view-visibility-panel__screens' ) );
		await expect( screenChoices ).toBeVisible();
		await expect(
			screenChoices.getByRole( 'checkbox', { name: 'メニュー一覧' } )
		).toBeVisible();
		const listCheckbox = page.getByRole( 'checkbox', {
			name: 'メニュー一覧',
		} );
		const reason = 'この画面で隠すには、先にほかの画面を選んでください。';
		// 最後の1画面にも Tab で到達し、理由を読み上げられる状態にする。
		await page.getByRole( 'radio', { name: '画面を選ぶ' } ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( listCheckbox ).toBeFocused();
		await expect( listCheckbox ).toHaveAttribute( 'aria-disabled', 'true' );
		const focusedOpacity = await listCheckbox.evaluate(
			( element ) => getComputedStyle( element ).opacity
		);
		expect( focusedOpacity ).toBe( '1' );
		await listCheckbox.evaluate( ( element: HTMLElement ) =>
			element.blur()
		);
		const normalOpacity = await listCheckbox.evaluate(
			( element ) => getComputedStyle( element ).opacity
		);
		console.log(
			`checkbox opacity focused=${ focusedOpacity } normal=${ normalOpacity }`
		);
		expect( normalOpacity ).toBe( '0.5' );
		await expect( page.getByText( reason ) ).toBeVisible();
		const helpId = await listCheckbox.getAttribute( 'aria-describedby' );
		expect( helpId ).toBeTruthy();
		await expect( page.locator( `[id="${ helpId }"]` ) ).toHaveText(
			reason
		);
		await listCheckbox.focus();
		await page.keyboard.press( 'Space' );
		await expect( listCheckbox ).toBeChecked();
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText(
			reason
		);
		// Playwright は aria-disabled を操作不可と判定するため、実際のポインター座標で押す。
		const checkboxBox = await listCheckbox.boundingBox();
		expect( checkboxBox ).not.toBeNull();
		await page.mouse.click(
			checkboxBox!.x + checkboxBox!.width / 2,
			checkboxBox!.y + checkboxBox!.height / 2
		);
		await expect( listCheckbox ).toBeChecked();
		const editorHiddenViews = await page.evaluate( () => {
			const data = ( window as any ).wp.data;
			const group = data
				.select( 'core/block-editor' )
				.getBlocks()
				.find( ( block: any ) => block.name === 'core/group' );
			return group.attributes.vkbmHiddenViews;
		} );
		expect( editorHiddenViews ).toEqual( [
			'booking',
			'detail',
			'confirm',
			'auth',
			'account',
		] );
		await page.getByRole( 'checkbox', { name: 'メニュー詳細' } ).check();
		// 保存属性とラジオが元に戻す・やり直す後も一致する。
		await page.evaluate( () =>
			( window as any ).wp.data.dispatch( 'core/editor' ).undo()
		);
		await expect(
			page.getByRole( 'radio', { name: 'メニュー一覧のみ' } )
		).toBeChecked();
		await page.evaluate( () =>
			( window as any ).wp.data.dispatch( 'core/editor' ).redo()
		);
		await expect(
			page.getByRole( 'radio', { name: '画面を選ぶ' } )
		).toBeChecked();
		await expect( listCheckbox ).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await listCheckbox.uncheck();
		await expect( listCheckbox ).not.toBeChecked();
		await expect( page.locator( `[id="${ helpId }"]` ) ).toHaveCount( 0 );
		await page.getByRole( 'radio', { name: 'メニュー一覧のみ' } ).check();
		await page.evaluate( () =>
			( window as any ).wp.data.dispatch( 'core/editor' ).undo()
		);
		await page.getByRole( 'radio', { name: 'すべての画面' } ).check();
		await expect(
			page.getByRole( 'radio', { name: 'すべての画面' } )
		).toBeChecked();
		await expect( panelIcon ).not.toHaveClass( /is-active/ );
		await page.getByRole( 'radio', { name: 'メニュー一覧のみ' } ).check();
		await page.locator( '.editor-post-publish-button' ).click();
		await expect
			.poll( () =>
				wpEvalPhp(
					`$blocks = parse_blocks( get_post( ${ pageId } )->post_content ); echo wp_json_encode( $blocks[0]['attrs']['vkbmHiddenViews'] ?? array() );`
				)
			)
			.toBe( '["detail","booking","confirm","auth","account"]' );
		await page.reload();
		await canvas.locator( '[data-type="core/group"]' ).first().waitFor();
		await selectGroup();
		await page.getByRole( 'button', { name: '予約画面での表示' } ).click();
		await expect(
			page.getByRole( 'radio', { name: 'メニュー一覧のみ' } )
		).toBeChecked();
	} );

	test( '同期パターン内に予約ブロックがあるグループを編集画面で保護する', async ( {
		page,
	} ) => {
		const patternId = Number(
			wpEvalPhp(
				`echo wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Reservation pattern 1338', 'post_content' => '<!-- wp:vk-booking-manager/reservation --><div class="wp-block-vk-booking-manager-reservation vkbm-reservation-block"></div><!-- /wp:vk-booking-manager/reservation -->' ) );`
			)
		);
		const nestedPageId = Number(
			wpEvalPhp(
				`echo wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Nested pattern 1338', 'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:block {"ref":${ patternId }} /--></div><!-- /wp:group -->' ) );`
			)
		);
		try {
			await loginAsAdmin( page );
			await page.goto(
				`/wp-admin/post.php?post=${ nestedPageId }&action=edit`
			);
			const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
			await canvas
				.locator( '[data-type="core/group"]' )
				.first()
				.waitFor();
			await page.evaluate( () => {
				const data = ( window as any ).wp.data;
				const group = data
					.select( 'core/block-editor' )
					.getBlocks()
					.find( ( block: any ) => block.name === 'core/group' );
				data.dispatch( 'core/block-editor' ).selectBlock(
					group.clientId
				);
			} );
			await page
				.getByRole( 'button', { name: '予約画面での表示' } )
				.click();
			await expect(
				page
					.locator( '.components-notice__content' )
					.getByText(
						'このブロックには予約ブロックが含まれるため、非表示にできません。'
					)
			).toBeVisible();
		} finally {
			wpEvalPhp(
				`wp_delete_post( ${ nestedPageId }, true ); wp_delete_post( ${ patternId }, true );`
			);
		}
	} );
} );
