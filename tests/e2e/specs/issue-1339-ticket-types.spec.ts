/** チケットの種類の保存と、投稿権限を持たない事業者の管理操作。 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpCliArgs, wpEvalPhp } from '../utils/helpers';

test( '事業者が種類を登録・再保存・ゴミ箱・復元・完全削除できる', async ( {
	page,
} ) => {
	// @step 事業者で3種類を登録・再保存し、ゴミ箱・復元・完全削除を操作する。
	// @check 名前と条件が保存され、事業者がすべての管理操作を完了できる。
	const login = `ticket-owner-${ Date.now() }`;
	const user = wpCliArgs( [
		'user',
		'create',
		login,
		`${ login }@example.test`,
		'--role=provider_owner',
		'--user_pass=ticket-test-password',
		'--porcelain',
	] ).trim();
	const menu = wpCliArgs( [
		'post',
		'create',
		'--post_type=vkbm_service_menu',
		'--post_status=publish',
		'--post_title=Ticket E2E menu',
		'--porcelain',
	] ).trim();
	const created: string[] = [];
	try {
		// edit_posts のない事業者で画面を開く。
		await loginAsAdmin( page, login, 'ticket-test-password' );
		for ( const example of [
			{ name: '月2回コース', mode: 'monthly', unlimited: '0', uses: '2' },
			{ name: '受け放題', mode: 'monthly', unlimited: '1', uses: '2' },
			{ name: '10回チケット', mode: 'once', unlimited: '0', uses: '10' },
		] ) {
			await page.goto(
				'/wp-admin/post-new.php?post_type=vkbm_ticket_type'
			);
			await expect(
				page.locator( '.vkbm-ticket-form' ).first()
			).toBeVisible();
			await page.locator( '#vkbm-ticket-name' ).fill( example.name );
			await page
				.locator(
					`[name="vkbm_ticket[grant_mode]"][value="${ example.mode }"]`
				)
				.check();
			await page
				.locator(
					`[name="vkbm_ticket[unlimited]"][value="${ example.unlimited }"]`
				)
				.check();
			if ( example.unlimited === '0' ) {
				await page
					.locator( '[name="vkbm_ticket[uses]"]' )
					.fill( example.uses );
			}
			await page
				.locator(
					`[name="vkbm_ticket[menu_ids][]"][value="${ menu }"]`
				)
				.check();
			// 絞り込みのEnterで保存されず、選択済みの候補も失われない。
			const beforeSearch = page.url();
			await page.locator( '#vkbm-ticket-search' ).fill( 'Ticket' );
			await page.locator( '#vkbm-ticket-search' ).press( 'Enter' );
			await expect( page ).toHaveURL( beforeSearch );
			await page.locator( '#vkbm-ticket-save-button' ).click();
			await page.waitForURL( /post\.php\?post=/ );
			const id = new URL( page.url() ).searchParams.get( 'post' )!;
			created.push( id );
			// 再保存は同じURLに戻るため、クリック前から次の文書の読み込みを待つ。
			await Promise.all( [
				page.waitForEvent( 'domcontentloaded' ),
				page.locator( '#vkbm-ticket-save-button' ).click(),
			] );
			await expect( page.locator( '#vkbm-ticket-name' ) ).toHaveValue(
				example.name
			);
			const saved = JSON.parse(
				wpEvalPhp(
					`echo wp_json_encode(get_post_meta(${ id }, '_vkbm_ticket_type_rules', true));`
				).trim()
			);
			expect( saved.uses ).toBe(
				example.unlimited === '1' ? null : Number( example.uses )
			);
			expect( saved.menu_ids ).toContain( Number( menu ) );
		}
		await expect( page.locator( '.vkbm-ticket-status' ) ).toContainText(
			'登録済み'
		);
		// ゴミ箱への移動が終わってから、ゴミ箱の一覧を開く。
		await page.locator( '#delete-action a' ).click();
		await page.waitForURL(
			( url ) =>
				url.pathname.endsWith( '/edit.php' ) &&
				url.searchParams.get( 'post_type' ) === 'vkbm_ticket_type'
		);
		await page.goto(
			'/wp-admin/edit.php?post_type=vkbm_ticket_type&post_status=trash'
		);
		const id = created[ created.length - 1 ];
		await page.locator( `#post-${ id }` ).hover();
		// 復元は同じ一覧へ戻るため、クリック前から次の文書の読み込みを待つ。
		await Promise.all( [
			page.waitForEvent( 'domcontentloaded' ),
			page.locator( `#post-${ id } .untrash a` ).click(),
		] );
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		await expect( page.locator( '#vkbm-ticket-name' ) ).toHaveValue(
			'10回チケット'
		);
		// ゴミ箱への移動が終わってから、ゴミ箱の一覧を開く。
		await page.locator( '#delete-action a' ).click();
		await page.waitForURL(
			( url ) =>
				url.pathname.endsWith( '/edit.php' ) &&
				url.searchParams.get( 'post_type' ) === 'vkbm_ticket_type'
		);
		await page.goto(
			'/wp-admin/edit.php?post_type=vkbm_ticket_type&post_status=trash'
		);
		await page.locator( `#post-${ id }` ).hover();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.locator( `#post-${ id } .delete a` ).click();
		await expect( page.locator( `#post-${ id }` ) ).toHaveCount( 0 );
		created.pop();
	} finally {
		// このテストで作ったデータだけを片付ける。
		for ( const id of [ ...created, menu ] ) {
			try {
				wpCliArgs( [ 'post', 'delete', id, '--force' ] );
			} catch ( error ) {
				console.error(
					`チケットテストの投稿 ${ id } の削除に失敗`,
					error
				);
			}
		}
		try {
			wpCliArgs( [ 'user', 'delete', user, '--yes' ] );
		} catch ( error ) {
			console.error(
				`チケットテストの利用者 ${ user } の削除に失敗`,
				error
			);
		}
	}
} );

test( '購読者は一覧・追加画面・保存にアクセスできない', async ( { page } ) => {
	// @step 購読者で一覧・追加画面を開き、保存リクエストを送る。
	// @check すべて403となり、チケットの種類を管理できない。
	const login = `ticket-subscriber-${ Date.now() }`;
	const user = wpCliArgs( [
		'user',
		'create',
		login,
		`${ login }@example.test`,
		'--role=subscriber',
		'--user_pass=ticket-test-password',
		'--porcelain',
	] ).trim();
	try {
		await loginAsAdmin( page, login, 'ticket-test-password' );
		for ( const path of [
			'/wp-admin/edit.php?post_type=vkbm_ticket_type',
			'/wp-admin/post-new.php?post_type=vkbm_ticket_type',
		] ) {
			const response = await page.goto( path );
			expect( response?.status() ).toBe( 403 );
		}
		const response = await page.request.post( '/wp-admin/post.php', {
			form: {
				action: 'editpost',
				post_type: 'vkbm_ticket_type',
				post_title: 'Denied',
				post_ID: '0',
			},
		} );
		expect( response.status() ).toBe( 403 );
	} finally {
		try {
			wpCliArgs( [ 'user', 'delete', user, '--yes' ] );
		} catch ( error ) {
			console.error(
				`チケットテストの利用者 ${ user } の削除に失敗`,
				error
			);
		}
	}
} );
