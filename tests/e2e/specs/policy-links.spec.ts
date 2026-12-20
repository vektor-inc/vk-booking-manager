import { test, expect } from '@playwright/test';
import { wpCliArgs, wpEvalPhp } from '../utils/helpers';

// 設定と作成したページを最後に戻し、他のテストへ影響を残さない。
test.describe( '規約・ポリシーリンク', () => {
	test.setTimeout( 120000 );
	let settings: string;
	let pageId: string;
	let emptyPageId: string;
	test.beforeAll( () => {
		settings = wpEvalPhp(
			'echo wp_json_encode(get_option("vkbm_provider_settings"));'
		);
		wpEvalPhp(
			'$s=get_option("vkbm_provider_settings"); $s["provider_cancellation_policy"]="<b>キャンセル本文</b>"; $s["provider_terms_of_service"]=str_repeat("長い規約本文\\n",300); $s["provider_privacy_policy_mode"]="content"; $s["provider_privacy_policy_content"]="個人情報本文"; $s["reservation_show_footer"]=true; update_option("vkbm_provider_settings",$s);'
		);
		pageId = wpCliArgs( [
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			'--post_title=Policy Links Test',
			'--post_content=<!-- wp:vk-booking-manager/policy-links /--><!-- wp:vk-booking-manager/policy-links /--><!-- wp:vk-booking-manager/reservation --><div class="wp-block-vk-booking-manager-reservation vkbm-reservation-block"></div><!-- /wp:vk-booking-manager/reservation -->',
			'--porcelain',
		] );
		emptyPageId = wpCliArgs( [
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			'--post_title=No Policy Test',
			'--post_content=<!-- wp:paragraph --><p>empty</p><!-- /wp:paragraph -->',
			'--porcelain',
		] );
	} );
	test.afterAll( () => {
		wpCliArgs( [
			'option',
			'update',
			'vkbm_provider_settings',
			settings,
			'--format=json',
		] );
		for ( const id of [ pageId, emptyPageId ] ) {
			if ( id ) {
				wpCliArgs( [ 'post', 'delete', id, '--force' ] );
			}
		}
	} );

	test( '開閉・フォーカス・予約フッターの回帰', async ( { page } ) => {
		await page.goto( `/?page_id=${ pageId }` );
		const trigger = page.locator( '[data-vkbm-policy-open]' ).first();
		expect(
			( await trigger.boundingBox() )!.height
		).toBeGreaterThanOrEqual( 44 );
		const dialog = page.locator( 'dialog' ).first();
		// 同じページの各ブロックでIDが重ならない。
		const ids = await page
			.locator( 'dialog' )
			.evaluateAll( ( elements ) =>
				elements.map( ( element ) => element.id )
			);
		expect( new Set( ids ).size ).toBe( ids.length );
		for ( const method of [ 'escape', 'button', 'backdrop' ] ) {
			await trigger.click();
			await expect( dialog ).toBeVisible();
			await expect(
				dialog.locator( '[data-vkbm-policy-close]' )
			).toBeFocused();
			await expect(
				dialog.locator( '.vkbm-policy-links__body' )
			).toHaveText( '<b>キャンセル本文</b>' );
			await expect( page.locator( 'body' ) ).toHaveCSS(
				'overflow',
				'hidden'
			);
			if ( method === 'escape' ) {
				await page.keyboard.press( 'Tab' );
				await dialog.locator( '[data-vkbm-policy-close]' ).focus();
				const colors = await dialog.evaluate( ( element ) => {
					const panel = element.querySelector(
						'.vkbm-policy-links__panel'
					)!;
					const body = element.querySelector(
						'.vkbm-policy-links__body'
					)!;
					const close = element.querySelector(
						'[data-vkbm-policy-close]'
					)!;
					return {
						background: getComputedStyle( panel ).backgroundColor,
						text: getComputedStyle( body ).color,
						close: getComputedStyle( close ).color,
						outline: getComputedStyle( close ).outlineColor,
						width: getComputedStyle( close ).outlineWidth,
					};
				} );
				const luminance = ( rgb: string ) => {
					const values = rgb
						.match( /[\d.]+/g )!
						.slice( 0, 3 )
						.map( ( value ) => {
							const channel = Number( value ) / 255;
							return channel <= 0.04045
								? channel / 12.92
								: ( ( channel + 0.055 ) / 1.055 ) ** 2.4;
						} );
					return (
						values[ 0 ] * 0.2126 +
						values[ 1 ] * 0.7152 +
						values[ 2 ] * 0.0722
					);
				};
				const background = luminance( colors.background );
				for ( const color of [
					colors.text,
					colors.close,
					colors.outline,
				] ) {
					const foreground = luminance( color );
					expect(
						( Math.max( background, foreground ) + 0.05 ) /
							( Math.min( background, foreground ) + 0.05 )
					).toBeGreaterThanOrEqual( 4.5 );
				}
				expect( parseFloat( colors.width ) ).toBeGreaterThanOrEqual(
					2
				);
				console.log( 'Dialog design check:', colors );
				await page.screenshot( {
					path: '/tmp/issue728-dialog-desktop.png',
				} );
			}

			if ( method === 'escape' ) {
				await page.keyboard.press( 'Escape' );
			}
			if ( method === 'button' ) {
				await dialog.locator( '[data-vkbm-policy-close]' ).click();
			}
			if ( method === 'backdrop' ) {
				await dialog.click( { position: { x: 2, y: 2 } } );
			}
			await expect( dialog ).not.toBeVisible();
			await expect( trigger ).toBeFocused();
		}
		const footer = page.locator( '.vkbm-reservation-footer' );
		await footer
			.getByRole( 'button', { name: 'キャンセルポリシー', exact: true } )
			.click();
		await expect( page.locator( '.vkbm-footer-modal' ) ).toContainText(
			'<b>キャンセル本文</b>'
		);
		await expect(
			page.locator( '.vkbm-footer-modal__close' )
		).toBeFocused();
		await page.keyboard.press( 'Escape' );
		await expect( page.locator( '.vkbm-footer-modal' ) ).not.toBeVisible();
		await page
			.locator( '.vkbm-policy-links' )
			.nth( 1 )
			.getByRole( 'button', { name: 'プライバシーポリシー' } )
			.click();
		await expect(
			page.locator( 'dialog[open] .vkbm-policy-links__body' )
		).toHaveText( '個人情報本文' );
	} );

	test( '本文の選択を背景で離しても閉じない', async ( { page } ) => {
		await page.goto( `/?page_id=${ pageId }` );
		await page.locator( '[data-vkbm-policy-open]' ).first().click();
		const body = page.locator( 'dialog[open] .vkbm-policy-links__body' );
		const box = await body.boundingBox();
		await page.mouse.move( box!.x + 5, box!.y + 10 );
		await page.mouse.down();
		await page.mouse.move( 2, 2, { steps: 10 } );
		await page.mouse.up();
		await expect( page.locator( 'dialog[open]' ) ).toBeVisible();
	} );

	test( 'URL指定のプライバシーと本文リンクの文字色', async ( { page } ) => {
		// URLと本文が混在しても、文字色設定を同じように受け継ぐ。
		wpEvalPhp(
			'$s=get_option("vkbm_provider_settings"); $s["provider_privacy_policy_mode"]="url"; $s["provider_privacy_policy_url"]="https://example.com/privacy/"; update_option("vkbm_provider_settings",$s);'
		);
		try {
			await page.goto( `/?page_id=${ pageId }` );
			const block = page.locator( '.vkbm-policy-links' ).first();
			await block.evaluate( ( element ) => {
				element.style.color = 'rgb(128, 0, 0)';
			} );
			const link = block.getByRole( 'link', {
				name: 'プライバシーポリシー（新しいタブで開きます）',
			} );
			await expect( link ).toHaveAttribute(
				'href',
				'https://example.com/privacy/'
			);
			await expect( link ).toHaveAttribute( 'target', '_blank' );
			await expect( link ).toHaveAttribute(
				'rel',
				'noopener noreferrer'
			);
			await expect( link ).toHaveCSS( 'color', 'rgb(128, 0, 0)' );
			await expect(
				block.getByRole( 'button', { name: 'キャンセルポリシー' } )
			).toHaveCSS( 'color', 'rgb(128, 0, 0)' );
			await page
				.context()
				.route( 'https://example.com/privacy/', ( route ) =>
					route.fulfill( { body: 'privacy destination' } )
				);
			const popupPromise = page.waitForEvent( 'popup' );
			await link.click();
			const popup = await popupPromise;
			await expect( popup ).toHaveURL( 'https://example.com/privacy/' );
			await popup.close();
		} finally {
			wpEvalPhp(
				'$s=get_option("vkbm_provider_settings"); $s["provider_privacy_policy_mode"]="content"; update_option("vkbm_provider_settings",$s);'
			);
		}
	} );

	test( '長い本文を Tab で選び、キーボードでスクロールできる', async ( {
		page,
	} ) => {
		await page.setViewportSize( { width: 375, height: 667 } );
		await page.goto( `/?page_id=${ pageId }` );
		// 長い規約本文を開き、初期フォーカスから Tab で本文へ移る。
		await page
			.locator( '.vkbm-policy-links' )
			.first()
			.getByRole( 'button', { name: 'システム利用規約' } )
			.click();
		const dialog = page.locator( 'dialog[open]' );
		const close = dialog.locator( '[data-vkbm-policy-close]' );
		const body = dialog.getByRole( 'region', { name: 'システム利用規約' } );
		await expect( close ).toBeFocused();
		await expect( body ).toHaveAttribute( 'tabindex', '0' );
		await page.keyboard.press( 'Tab' );
		await expect( body ).toBeFocused();
		const maxScroll = await body.evaluate(
			( element ) => element.scrollHeight - element.clientHeight
		);
		expect( maxScroll ).toBeGreaterThan( 0 );
		const before = await body.evaluate( ( element ) => element.scrollTop );
		await page.keyboard.press( 'End' );
		await expect
			.poll( () => body.evaluate( ( element ) => element.scrollTop ) )
			.toBeGreaterThan( before );
	} );

	test( '375pxで本文だけスクロール・配置と条件付きアセット', async ( {
		page,
	} ) => {
		await page.setViewportSize( { width: 375, height: 667 } );
		await page.goto( `/?page_id=${ pageId }` );
		const list = page
			.locator( '.vkbm-policy-links' )
			.first()
			.locator( 'ul' );
		await expect( list.locator( 'li' ) ).toHaveCount( 3 );
		const layout = await list.evaluate( ( element ) => {
			const items = Array.from( element.querySelectorAll( 'li' ) );
			return items.map( ( item ) => {
				const link = item.querySelector( 'button, a' )!;
				const row = item.getBoundingClientRect();
				const hit = link.getBoundingClientRect();
				return {
					y: row.y,
					width: row.width,
					hitWidth: hit.width,
					hitHeight: hit.height,
					separator: getComputedStyle( item ).borderTopStyle,
					arrow: getComputedStyle( link, '::after' ).content,
				};
			} );
		} );
		expect( layout[ 0 ].y ).toBeLessThan( layout[ 1 ].y );
		expect( layout[ 1 ].y ).toBeLessThan( layout[ 2 ].y );
		for ( const row of layout ) {
			expect( row.hitWidth ).toBeGreaterThanOrEqual( row.width - 1 );
			expect( row.hitHeight ).toBeGreaterThanOrEqual( 44 );
			expect( row.arrow ).toContain( '›' );
		}
		expect( layout[ 1 ].separator ).toBe( 'dashed' );
		await list.evaluate( ( element ) => {
			element
				.closest( '.vkbm-policy-links' )!
				.setAttribute(
					'style',
					'background: rgb(85, 45, 20); color: white'
				);
		} );
		await expect( list.locator( 'li' ).nth( 1 ) ).toHaveCSS(
			'border-top-color',
			/color|rgba|rgb/
		);
		await page
			.locator( '.vkbm-policy-links' )
			.first()
			.getByRole( 'button', { name: 'システム利用規約' } )
			.click( { position: { x: layout[ 1 ].hitWidth - 4, y: 22 } } );
		const panel = page.locator( 'dialog[open] .vkbm-policy-links__panel' );
		const box = await panel.boundingBox();
		expect( box!.x ).toBeGreaterThanOrEqual( 0 );
		expect( box!.x + box!.width ).toBeLessThanOrEqual( 375 );
		const body = page.locator( 'dialog[open] .vkbm-policy-links__body' );
		expect(
			await body.evaluate(
				( element ) => element.scrollHeight > element.clientHeight
			)
		).toBeTruthy();
		await body.evaluate( ( element ) => {
			element.scrollTop = 200;
		} );
		await expect(
			page.locator( 'dialog[open] [data-vkbm-policy-close]' )
		).toBeInViewport();
		await page.screenshot( { path: '/tmp/issue728-dialog-mobile.png' } );
		await page.goto( `/?page_id=${ emptyPageId }` );
		expect( await page.content() ).not.toMatch(
			/policy-links\/(?:view\.js|style-index\.css)/
		);
	} );

	test( 'ブロックテーマのフッターテンプレートパーツ', async ( { page } ) => {
		const theme = wpCliArgs( [ 'option', 'get', 'stylesheet' ] );
		let partId = '';
		try {
			wpCliArgs( [
				'theme',
				'install',
				'twentytwentyfour',
				'--activate',
			] );
			partId = wpEvalPhp(
				'$id=wp_insert_post(["post_type"=>"wp_template_part","post_status"=>"publish","post_name"=>"footer","post_title"=>"Policy Footer","post_content"=>"<!-- wp:vk-booking-manager/policy-links /-->","tax_input"=>["wp_theme"=>["twentytwentyfour"]]]); wp_set_object_terms($id,"twentytwentyfour","wp_theme"); echo $id;'
			);
			await page.goto( `/?page_id=${ emptyPageId }` );
			await page
				.locator( '.vkbm-policy-links' )
				.getByRole( 'button', { name: 'キャンセルポリシー' } )
				.click();
			await expect( page.locator( 'dialog[open]' ) ).toContainText(
				'<b>キャンセル本文</b>'
			);
		} finally {
			wpCliArgs( [ 'theme', 'activate', theme ] );
			if ( partId ) {
				wpCliArgs( [ 'post', 'delete', partId, '--force' ] );
			}
		}
	} );
} );
