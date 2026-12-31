/**
 * issue #1395: サービスメニューの編集画面で、詳細ページ用のパターンを挿入する。
 *
 * 不正なブロックの判定はブロックエディター（JavaScript）の保存形式との比較で決まり、
 * PHPUnit では確かめられないため E2E で確かめる。
 * パターンの一覧はサイトから取得するので、パターンを足しても自動で対象に入る。
 * VK Blocks を使うパターンは VK Blocks が無いと登録されないため、このテストの間だけ
 * VK Blocks（無料版）を有効にする。
 */
// @category サービスメニュー・ブロック表示
import { test, expect } from '@playwright/test';
import {
	wpCliArgs,
	wpEvalPhp,
	loginAsAdmin,
	setAdminBlockEditorPreferences,
} from '../utils/helpers';
import {
	ensurePluginActive,
	restorePlugin,
	runAllCleanups,
	type PluginChanges,
} from '../utils/plugin-state';

test.describe( 'サービスメニューの詳細ページ用パターン', () => {
	let preferencesSnapshot = '';
	let postId = 0;
	// このテストが VK Blocks に行った変更（終了後にこの分だけを戻す）。
	let vkBlocksChanges: PluginChanges = {
		installed: false,
		activated: false,
	};

	const runWpCli = ( args: string[] ) => wpCliArgs( args, { stdio: 'pipe' } );

	test.beforeAll( () => {
		// VK Blocks を有効にする（未インストールなら wordpress.org から入れる）。
		test.setTimeout( 180_000 );
		vkBlocksChanges = { installed: false, activated: false };
		ensurePluginActive( 'vk-blocks', runWpCli, vkBlocksChanges );

		preferencesSnapshot = wpEvalPhp(
			`global $wpdb; $user=get_user_by('login','admin'); echo base64_encode(serialize(get_user_meta($user->ID,$wpdb->get_blog_prefix().'persisted_preferences',false)));`
		).trim();
		setAdminBlockEditorPreferences();
	} );

	test.afterAll( () => {
		// どれかが失敗しても残りを戻せるように、1 つずつ独立して実行する。
		runAllCleanups( [
			() => restorePlugin( 'vk-blocks', runWpCli, vkBlocksChanges ),
			() => {
				if ( postId ) {
					wpEvalPhp( `wp_delete_post( ${ postId }, true );` );
				}
			},
			() => {
				if ( preferencesSnapshot ) {
					wpEvalPhp(
						`global $wpdb; $user=get_user_by('login','admin'); $key=$wpdb->get_blog_prefix().'persisted_preferences'; delete_user_meta($user->ID,$key); foreach(unserialize(base64_decode('${ preferencesSnapshot }')) as $v) add_user_meta($user->ID,$key,$v);`
					);
				}
			},
		] );
	} );

	// @title サービスメニューの編集画面でパターンを挿入しても不正なブロックにならない
	test( 'パターンを挿入しても不正なブロックにならない', async ( {
		page,
	} ) => {
		// @step 管理者でログインし、サービスメニューの新規追加画面を開く
		await loginAsAdmin( page );
		await page.goto( '/wp-admin/post-new.php?post_type=vkbm_service_menu' );
		await page.waitForFunction(
			() =>
				( window as any ).wp?.data
					?.select( 'core/editor' )
					?.getCurrentPostId()
		);
		postId = await page.evaluate( () =>
			( window as any ).wp.data.select( 'core/editor' ).getCurrentPostId()
		);

		// @step 挿入ツールの「パターン」で VK Booking Manager の分類を開き、パターンを挿入する
		await page.locator( '.editor-document-tools__inserter-toggle' ).click();
		const inserter = page.locator( '.block-editor-inserter__menu' );
		await inserter.getByRole( 'tab' ).nth( 1 ).click();
		await inserter
			.getByRole( 'tab', {
				name: /\[ VKBM \].*FAQ|\[ VKBM \] よくある質問/,
			} )
			.click();
		await page
			.locator( '.block-editor-block-patterns-list__item' )
			.first()
			.click();

		// @check 挿入したパターンのブロックが本文に入る
		await expect
			.poll( () =>
				page.evaluate( () =>
					( window as any ).wp.data
						.select( 'core/block-editor' )
						.getBlockCount()
				)
			)
			.toBeGreaterThan( 0 );

		// @step 登録されているすべてのパターンを本文に挿入する
		const result = await page.evaluate( async () => {
			const { wp } = window as any;
			const patterns = (
				await wp.apiFetch( { path: '/wp/v2/block-patterns/patterns' } )
			).filter( ( pattern: any ) =>
				pattern.name.startsWith( 'vk-booking-manager/' )
			);
			wp.data.dispatch( 'core/block-editor' ).resetBlocks( [] );
			for ( const pattern of patterns ) {
				wp.data
					.dispatch( 'core/block-editor' )
					.insertBlocks( wp.blocks.parse( pattern.content ) );
			}

			const invalid: string[] = [];
			const walk = ( blocks: any[] ) =>
				blocks.forEach( ( block ) => {
					// core/pattern が残るのは、ページ全体のパターンの参照が展開されていないとき。
					if (
						! block.isValid ||
						block.name === 'core/missing' ||
						block.name === 'core/pattern'
					) {
						invalid.push( block.name );
					}
					walk( block.innerBlocks );
				} );
			walk( wp.data.select( 'core/block-editor' ).getBlocks() );

			return {
				names: patterns.map( ( pattern: any ) => pattern.name ),
				invalid,
			};
		} );

		// @check VK Blocks のブロックを使うパターンとページ全体のパターンも含まれ、不正なブロックが 1 つも無い
		expect( result.names ).toEqual(
			expect.arrayContaining( [
				'vk-booking-manager/slider-introduction',
				'vk-booking-manager/faq-open',
				'vk-booking-manager/page-activity',
				'vk-booking-manager/page-lodging',
				'vk-booking-manager/page-salon-lesson',
			] )
		);
		expect( result.invalid ).toEqual( [] );
		// @check 編集画面に「想定されていないか無効なコンテンツ」の警告が出ていない
		await expect(
			page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.block-editor-warning' )
		).toHaveCount( 0 );
	} );

	test( '固定ページの編集画面にはパターンが出ない', async ( { page } ) => {
		// @step 管理者でログインし、固定ページの新規追加画面を開く
		await loginAsAdmin( page );
		await page.goto( '/wp-admin/post-new.php?post_type=page' );
		await page.waitForFunction(
			() =>
				( window as any ).wp?.data
					?.select( 'core/editor' )
					?.getCurrentPostType()
		);

		// @check 挿入できるパターンに VK Booking Manager のものが無い
		const names = await page.evaluate( () =>
			( window as any ).wp.data
				.select( 'core/block-editor' )
				.__experimentalGetAllowedPatterns()
				.map( ( pattern: any ) => pattern.name )
				.filter( ( name: string ) =>
					name.startsWith( 'vk-booking-manager/' )
				)
		);
		expect( names ).toEqual( [] );
	} );
} );
