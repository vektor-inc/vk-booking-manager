/** 会員のチケットを店舗が付与し、残り回数を確認する操作。 */
// @category 管理画面
import { test, expect } from '@playwright/test';
import { loginAsAdmin, wpCliArgs, wpEvalPhp } from '../utils/helpers';

for ( const role of [ 'administrator', 'provider_owner' ] ) {
	test( `${ role } が会員への付与・追加・取り消しを操作できる`, async ( {
		page,
	} ) => {
		test.setTimeout( 120000 );
		// @step 店舗でログインし、チケットのない会員を開く。
		// @check 会員本人の名前とチケットなしの案内が表示される。
		const stamp = Date.now();
		const actor = `ticket-actor-${ role }-${ stamp }`;
		const member = wpCliArgs( [
			'user',
			'create',
			`ticket-member-${ role }-${ stamp }`,
			`ticket-member-${ role }-${ stamp }@example.test`,
			'--role=subscriber',
			'--porcelain',
		] ).trim();
		const actorId = wpCliArgs( [
			'user',
			'create',
			actor,
			`${ actor }@example.test`,
			`--role=${ role }`,
			'--user_pass=ticket-test-password',
			'--porcelain',
		] ).trim();
		const types: string[] = [];
		const menu = wpCliArgs( [
			'post',
			'create',
			'--post_type=vkbm_service_menu',
			'--post_status=publish',
			'--post_title=Ticket grant menu',
			'--porcelain',
		] ).trim();
		try {
			await loginAsAdmin( page, actor, 'ticket-test-password' );
			const url = `/wp-admin/edit.php?post_type=vkbm_service_menu&page=vkbm-member-tickets&member=${ member }`;
			await page.goto( url );
			await expect(
				page
					.getByText( 'チケットはありません', { exact: true } )
					.first()
			).toBeVisible();
			for ( const example of [
				{
					name: '月2回コース',
					mode: 'monthly',
					uses: '2',
					expected: '残り2回',
				},
				{
					name: '10回チケット',
					mode: 'once',
					uses: '10',
					expected: '残り10回',
				},
				{
					name: '受け放題',
					mode: 'monthly',
					uses: 'null',
					expected: '無制限',
				},
			] ) {
				// @step 各種類を選び、会員へ付与する。
				// @check 月2回・10回・無制限と、有効期限を画面で確認できる。
				const type = wpEvalPhp(
					`$id=wp_insert_post(array('post_type'=>'vkbm_ticket_type','post_title'=>'${ example.name }','post_status'=>'draft')); update_post_meta($id,'_vkbm_ticket_type_rules',array('grant_mode'=>'${ example.mode }','uses'=>${ example.uses },'validity_value'=>3,'validity_unit'=>'months','menu_ids'=>array(${ menu }))); wp_update_post(array('ID'=>$id,'post_status'=>'publish')); echo $id;`
				).trim();
				types.push( type );
				await page.goto( url );
				await page
					.locator( '[data-ticket-type-picker] select' )
					.selectOption( type );
				// @check 選択だけでは送信せず、種類を確定するまで前の種類を付与できない。
				await expect(
					page.locator( '#ticket-grant form[method="post"]' )
				).toBeHidden();
				await page
					.getByRole( 'button', { name: '種類を選ぶ', exact: true } )
					.click();
				await expect(
					page.locator( '#ticket-grant output' )
				).toContainText( example.name );
				// @check 確定後に別の種類を選ぶと、付与フォームと利用中の注意が一緒に隠れる。
				const grant = page.locator(
					'#ticket-grant form[method="post"]'
				);
				const picker = page.locator(
					'[data-ticket-type-picker] select'
				);
				const other = types.find( ( id ) => id !== type );
				if ( other ) {
					await picker.selectOption( other );
					await expect( grant ).toBeHidden();
					await expect(
						grant.locator( '[type="submit"]' )
					).toBeDisabled();
					await picker.selectOption( type );
					await expect( grant ).toBeVisible();
				}
				await page
					.getByRole( 'button', { name: '付与する', exact: true } )
					.click();
				await expect( page.locator( '.notice-success' ) ).toContainText(
					'チケットを付与しました。'
				);
				if ( other ) {
					await page.goto( `${ url }&type_id=${ type }` );
					const notice = grant.getByText(
						/この会員は、この種類のチケットを利用中です/
					);
					await expect( notice ).toBeVisible();
					await picker.selectOption( other );
					await expect( grant ).toBeHidden();
					await expect( notice ).toBeHidden();
				}
				const row = page
					.locator( '.vkbm-grants-table tr' )
					.filter( { hasText: example.name } )
					.first();
				await expect( row ).toContainText( example.expected );
				if ( example.mode === 'monthly' && example.uses !== 'null' ) {
					// @step 毎月のチケットで回数を追加するダイアログを開き、12ヶ月先を選ぶ。
					// @check 全13ヶ月を年月で区別でき、未来月でも追加後の残り回数を確認できる。
					const add = row
						.locator( 'summary' )
						.filter( { hasText: '回数を追加' } );
					await expect( add ).toHaveClass( /\bbutton\b/ );
					await add.click();
					const dialog = page.getByRole( 'dialog' );
					const months = dialog.locator(
						'[name="target_month"] option'
					);
					await expect( months ).toHaveCount( 13 );
					const lastMonth = await months
						.last()
						.getAttribute( 'value' );
					await expect( months.last() ).toHaveText(
						/\d{4}年\d{1,2}月/
					);
					await dialog
						.locator( '[name="target_month"]' )
						.selectOption( lastMonth! );
					await dialog.locator( '[name="uses"]' ).fill( '3' );
					await expect( dialog.locator( 'output' ) ).toContainText(
						'残り5回'
					);
					// @step 確認した未来月へ回数を追加する。
					// @check 追加が保存でき、今月の回数へは加算されない。
					await dialog
						.getByRole( 'button', {
							name: '回数を追加',
							exact: true,
						} )
						.click();
					await expect(
						page.locator( '.notice-success' )
					).toBeVisible();
					await expect( row ).toContainText( '残り2回' );
				}
				if ( example.mode === 'once' ) {
					await expect( row.locator( 'td' ).nth( 2 ) ).toContainText(
						/\d{4}年\d{1,2}月\d{1,2}日/
					);
					// @step 回数を追加し、チケットを取り消す。
					// @check 追加後の残り12回と、取り消し済みの状態が表示される。
					const add = row
						.locator( 'summary' )
						.filter( { hasText: '回数を追加' } );
					await expect( add ).toHaveClass( /\bbutton\b/ );
					await add.click();
					const dialog = page.getByRole( 'dialog' );
					await dialog.locator( '[name="uses"]' ).fill( '2' );
					await dialog
						.getByRole( 'button', {
							name: '回数を追加',
							exact: true,
						} )
						.click();
					await expect( row ).toContainText( '残り12回' );
					const cancel = row
						.locator( 'summary' )
						.filter( { hasText: '取り消す' } );
					await expect( cancel ).toHaveClass( /\bbutton\b/ );
					await cancel.click();
					await page
						.getByRole( 'dialog' )
						.getByRole( 'button', {
							name: '取り消す',
							exact: true,
						} )
						.click();
					await expect(
						page.locator( 'section' ).filter( {
							has: page.getByRole( 'heading', {
								name: '終わったチケット',
							} ),
						} )
					).toContainText( '取り消し' );
				}
			}
		} finally {
			wpCliArgs( [ 'user', 'delete', member, '--yes' ] );
			wpCliArgs( [ 'user', 'delete', actorId, '--yes' ] );
			for ( const type of types ) {
				wpCliArgs( [ 'post', 'delete', type, '--force' ] );
			}
			wpCliArgs( [ 'post', 'delete', menu, '--force' ] );
		}
	} );
}

// @title チケットの終了前に予約キャンセルの影響を確認できる
// ブラウザのダイアログと選択肢の切り替えを検証するためE2Eで扱う。
test( '終了方法を切り替えると対象予約と通知の説明が変わる', async ( {
	page,
} ) => {
	test.setTimeout( 120000 );
	const fixture = JSON.parse(
		wpEvalPhp( `
		wp_set_current_user(1);
		$member=wp_insert_user(array('user_login'=>'ticket-end-'.wp_generate_uuid4(),'user_email'=>wp_generate_uuid4().'@example.test','role'=>'subscriber'));
		$menu=wp_insert_post(array('post_type'=>'vkbm_service_menu','post_status'=>'publish','post_title'=>'Ticket end menu'));
		$type=wp_insert_post(array('post_type'=>'vkbm_ticket_type','post_status'=>'draft','post_title'=>'End course'));
		update_post_meta($type,'_vkbm_ticket_type_rules',array('grant_mode'=>'monthly','uses'=>2,'validity_value'=>null,'validity_unit'=>null,'menu_ids'=>array($menu)));
		wp_update_post(array('ID'=>$type,'post_status'=>'publish'));
		$result=(new \\VKBookingManager\\Tickets\\Ticket_Grants())->write($member,'grant',array('type_id'=>$type,'starts_on'=>current_datetime()->format('Y-m')),wp_generate_uuid4());
		if(is_wp_error($result)){throw new Exception($result->get_error_message());}
		$day=current_datetime()->modify('first day of next month')->format('Y-m-d');
		$booking=\\VKBookingManager\\Tickets\\Ticket_Booking::save($member,$menu,$day,1,wp_generate_uuid4(),function() use($member,$menu,$day) {
			$id=wp_insert_post(array('post_type'=>'vkbm_booking','post_status'=>'publish','post_author'=>$member,'post_title'=>'Ticket end reservation'));
			update_post_meta($id,'_vkbm_booking_service_id',$menu);
			update_post_meta($id,'_vkbm_booking_service_start',$day.' 10:00:00');
			update_post_meta($id,'_vkbm_booking_status','pending');
			return $id;
		});
		if(is_wp_error($booking)){throw new Exception($booking->get_error_message());}
		echo wp_json_encode(compact('member','menu','type','booking'));
	` )
	);
	try {
		await loginAsAdmin( page );
		await page.goto(
			`/wp-admin/edit.php?post_type=vkbm_service_menu&page=vkbm-member-tickets&member=${ fixture.member }`
		);
		// @step 終了ダイアログを開く。
		const end = page
			.locator( 'summary' )
			.filter( { hasText: '終わりにする' } );
		await expect( end ).toHaveClass( /\bbutton\b/ );
		await end.click();
		const dialog = page.getByRole( 'dialog' );
		// @check 対象と件数、通知と復元の注意を保存前に読める。
		await expect(
			dialog.locator( '[data-ticket-cancellations="end"]' )
		).toContainText( 'Ticket end reservation' );
		await expect(
			dialog.locator( '[data-ticket-cancellations="end"]' )
		).toContainText( '1件' );
		await dialog.locator( '[type="radio"][value="cancel"]' ).check();
		await expect(
			dialog.locator( '[data-ticket-cancellations="end"]' )
		).toBeHidden();
		await expect(
			dialog.locator( '[data-ticket-cancellations="cancel"]' )
		).toContainText( '予約は自動では戻りません' );
	} finally {
		wpCliArgs( [ 'post', 'delete', String( fixture.booking ), '--force' ] );
		wpCliArgs( [ 'user', 'delete', String( fixture.member ), '--yes' ] );
		wpCliArgs( [
			'post',
			'delete',
			String( fixture.type ),
			String( fixture.menu ),
			'--force',
		] );
	}
} );
