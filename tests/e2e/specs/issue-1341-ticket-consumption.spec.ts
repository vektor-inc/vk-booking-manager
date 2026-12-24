// @category 予約の確定・確認・キャンセル
import { test, expect, Page } from '@playwright/test';
import {
	wpEvalPhp,
	wpCliArgs,
	getServiceMenuId,
	loginAsAdmin,
	getCurrentAndNextTokyoMonths,
	getStaffId,
	createShiftForMonth,
} from '../utils/helpers';
import { checkConfirmConsents } from '../utils/consent-helpers';

// @title チケットで予約し、残数と終了時のキャンセルを画面で確認する
test.describe( 'Issue #1341 ticket consumption', () => {
	test.describe.configure( { mode: 'serial' } );
	let menu: number;
	let member: number;
	let type: number;
	let grant: number;
	let settings: string;
	const login = `user_ticket_${ Date.now() }`;
	const [ currentMonth, bookingMonth ] = getCurrentAndNextTokyoMonths();
	const followingMonth = {
		year: bookingMonth.year + ( bookingMonth.month === 12 ? 1 : 0 ),
		month: ( bookingMonth.month % 12 ) + 1,
	};
	let shiftSnapshot: Array< { id: number; days: unknown[] } >;
	let staff: number;
	const shiftQuery =
		() => `get_posts(array('post_type'=>'vkbm_shift','post_status'=>'any','numberposts'=>-1,'fields'=>'ids','meta_query'=>array(
		array('key'=>'_vkbm_shift_resource_id','value'=>${ staff }),
		array('key'=>'_vkbm_shift_year','value'=>${ followingMonth.year }),
		array('key'=>'_vkbm_shift_month','value'=>${ followingMonth.month })
	)))`;
	const password = 'Ticket1341-test!';
	test.beforeAll( () => {
		// 翌々月の既存シフトを復元できるよう、更新前のメタ値をすべて退避する。
		staff = Number( getStaffId() );
		shiftSnapshot = JSON.parse(
			wpEvalPhp(
				`echo wp_json_encode(array_map(function($id){return array('id'=>$id,'days'=>get_post_meta($id,'_vkbm_shift_days',false));},${ shiftQuery() }));`
			).trim()
		);
		createShiftForMonth(
			String( staff ),
			followingMonth.year,
			followingMonth.month
		);
		menu = Number( getServiceMenuId() );
		settings = wpCliArgs( [
			'option',
			'get',
			'vkbm_provider_settings',
			'--format=json',
		] ).trim();
		member = Number(
			wpCliArgs( [
				'user',
				'create',
				login,
				`${ login }@example.test`,
				'--role=subscriber',
				`--user_pass=${ password }`,
				'--porcelain',
			] ).trim()
		);
		const ids = JSON.parse(
			wpEvalPhp( `
   wp_set_current_user(1);
   $s=get_option('vkbm_provider_settings',array()); $s['provider_customer_booking_limit']=3; $s['booking_customer_mode']='both'; update_option('vkbm_provider_settings',$s);
   $type=wp_insert_post(array('post_type'=>'vkbm_ticket_type','post_title'=>'E2E monthly four','post_status'=>'draft'));
   update_post_meta($type,'_vkbm_ticket_type_rules',array('grant_mode'=>'monthly','uses'=>4,'validity_value'=>null,'validity_unit'=>null,'menu_ids'=>array(${ menu })));
   wp_update_post(array('ID'=>$type,'post_status'=>'publish'));
   $result=(new \\VKBookingManager\\Tickets\\Ticket_Grants())->write(${ member },'grant',array('type_id'=>$type,'starts_on'=>current_datetime()->format('Y-m')),wp_generate_uuid4());
   if(is_wp_error($result)){throw new Exception($result->get_error_message());}
   global $wpdb; $grant=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}vkbm_ticket_grants WHERE user_id=%d",${ member }));
   echo wp_json_encode(array($type,(int)$grant));
  ` ).trim()
		);
		[ type, grant ] = ids;
	} );
	test.afterAll( () => {
		// この実行で増えたシフトだけを消し、既存分はメタの有無・複数値も復元する。
		if ( shiftSnapshot ) {
			wpEvalPhp( `
				$snapshot=json_decode(base64_decode('${ Buffer.from(
					JSON.stringify( shiftSnapshot )
				).toString( 'base64' ) }'),true);
				$existing=array_column($snapshot,'id');
				foreach(${ shiftQuery() } as $id){if(!in_array($id,$existing,true)){wp_delete_post($id,true);}}
				foreach($snapshot as $shift){
					delete_post_meta($shift['id'],'_vkbm_shift_days');
					foreach($shift['days'] as $days){add_post_meta($shift['id'],'_vkbm_shift_days',$days);}
				}
			` );
		}
		wpCliArgs( [
			'option',
			'update',
			'vkbm_provider_settings',
			settings,
			'--format=json',
		] );
		wpCliArgs( [ 'user', 'delete', String( member ), '--yes' ] );
		wpCliArgs( [ 'post', 'delete', String( type ), '--force' ] );
	} );
	// 月の表示と読み込み完了を待ち、空きがない場合にも勝手に別の月へ進めない。
	const waitForMonth = async (
		page: Page,
		month: { year: number; month: number }
	) => {
		await expect( page.locator( '.vkbm-calendar__current' ) ).toHaveText(
			new RegExp( `^${ month.year }(?:年|/)0?${ month.month }月?$` ),
			{ timeout: 30000 }
		);
		await expect( page.locator( '.vkbm-calendar__spinner' ) ).toBeHidden();
	};
	const openBookingMonth = async ( page: Page ) => {
		await waitForMonth( page, currentMonth );
		await page.locator( '.vkbm-calendar__nav' ).nth( 1 ).click();
		await waitForMonth( page, bookingMonth );
	};
	const selectDate = async ( page: Page ) => {
		await page
			.locator( '.vkbm-calendar__day--available:not(:disabled)' )
			.first()
			.click();
	};
	const selectSlot = async ( page: Page ) => {
		await selectDate( page );
		await page
			.locator( '.vkbm-slot-list__item:not(:disabled)' )
			.first()
			.click();
	};
	test( 'ゲストはログインへ誘導し、人数入力を表示しない', async ( {
		page,
	} ) => {
		// @step 対象メニューを直接開く。
		// @check ゲストフォームより先にログインの導線があり、人数入力がない。
		await page.goto( `/booking/?menu_id=${ menu }` );
		await openBookingMonth( page );
		await expect(
			page.getByText( 'この予約にはチケットを使います', {
				exact: true,
			} )
		).toBeVisible();
		await expect(
			page.getByText(
				/チケットをお持ちの方は、\s*ログインしてご予約ください。/
			)
		).toBeVisible();
		await expect(
			page.locator( '.vkbm-plan-summary__guests input[type=number]' )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'button', { name: '予約に進む', exact: true } )
		).toBeDisabled();
		// @step 日時選択後、ログインへ移動する。
		// @check 選択した時間枠が下書きへ保存される。
		await selectSlot( page );
		const draftSaved = page.waitForResponse(
			( response ) =>
				response.request().method() === 'POST' &&
				response.url().includes( '/vkbm/v1/drafts' )
		);
		await page
			.locator( '#vkbm-ticket-guidance' )
			.getByRole( 'link', { name: 'ログイン', exact: true } )
			.click();
		const response = await draftSaved;
		expect( response.ok() ).toBeTruthy();
		expect( response.request().postDataJSON().slot ).toBeTruthy();
	} );
	test( '上限3件でも4件目が予約でき、月ごとの回数を案内する', async ( {
		page,
	} ) => {
		test.setTimeout( 180000 );
		await loginAsAdmin( page, login, password );
		// @step 同じ会員で月4回まで申し込み、確認と完了を往復する。
		// @check 4件目も成立し、予約投稿と消費記録が毎回1件ずつ増える。
		for ( let index = 0; index < 4; index++ ) {
			await page.goto( `/booking/?menu_id=${ menu }` );
			await openBookingMonth( page );
			await selectSlot( page );
			// @check 日時選択後の使用明細を、予約に進むボタンと同じ領域で案内する。
			await expect(
				page.locator(
					'.vkbm-plan-summary__actions #vkbm-ticket-guidance'
				)
			).toBeVisible();
			await expect(
				page.locator( '.vkbm-plan-summary__action' )
			).toHaveAttribute( 'aria-describedby', 'vkbm-ticket-guidance' );
			await expect(
				page.getByText( '使うチケット', { exact: true } )
			).toBeVisible();
			await page
				.getByRole( 'button', { name: '予約に進む', exact: true } )
				.click();
			await expect(
				page.locator( '.vkbm-confirm__summary' )
			).toBeVisible( { timeout: 30000 } );
			await checkConfirmConsents( page );
			await page
				.getByRole( 'button', {
					name: 'この内容で予約する',
					exact: true,
				} )
				.click();
			await expect(
				page.getByText( '予約後の残り回数', { exact: true } )
			).toBeVisible();
			await expect(
				page.locator( '.vkbm-confirm__complete' )
			).toBeVisible();
			const bookingIds = JSON.parse(
				wpEvalPhp(
					`echo wp_json_encode(get_posts(array('post_type'=>'vkbm_booking','post_status'=>'any','author'=>${ member },'fields'=>'ids','numberposts'=>-1)));`
				).trim()
			);
			expect( new Set( bookingIds ).size ).toBe( index + 1 );
			// @check 4件とも翌月の予約として保存され、月をまたいでいない。
			const bookingMonths = JSON.parse(
				wpEvalPhp(
					`echo wp_json_encode(array_map(function($id){return substr(get_post_meta($id,'_vkbm_booking_service_start',true),0,7);},array(${ bookingIds.join(
						','
					) })));`
				).trim()
			);
			expect( bookingMonths ).toEqual(
				Array( index + 1 ).fill(
					`${ bookingMonth.year }-${ String(
						bookingMonth.month
					).padStart( 2, '0' ) }`
				)
			);
			const consumedIds = JSON.parse(
				wpEvalPhp(
					`global $wpdb; echo wp_json_encode($wpdb->get_col("SELECT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id=${ grant } AND kind='consume'"));`
				).trim()
			);
			expect( consumedIds.map( Number ).sort() ).toEqual(
				bookingIds.map( Number ).sort()
			);
		}
		// @step 翌月を使い切った後、翌々月を選び直す。
		// @check 残りのある月が分かり、翌々月の予約へ進める。
		await page.goto( `/booking/?menu_id=${ menu }` );
		await openBookingMonth( page );
		await selectDate( page );
		await expect(
			page.getByRole( 'button', { name: '予約に進む', exact: true } )
		).toBeDisabled();
		await expect( page.getByRole( 'alert' ) ).toContainText(
			`${ bookingMonth.year }年${ bookingMonth.month }月は残り0回です。`
		);
		await expect( page.getByRole( 'alert' ) ).toContainText(
			`${ followingMonth.year }年${ followingMonth.month }月は残り4回です。`
		);
		await page.locator( '.vkbm-calendar__nav' ).nth( 1 ).click();
		await waitForMonth( page, followingMonth );
		await selectSlot( page );
		await expect(
			page.getByRole( 'button', { name: '予約に進む', exact: true } )
		).toBeEnabled();
	} );
	test( '代理予約で会員を選び、チケット画面へ移動できる', async ( {
		page,
	} ) => {
		await loginAsAdmin( page );
		await page.goto( `/booking/?menu_id=${ menu }` );
		await openBookingMonth( page );
		await selectSlot( page );
		// @check 店舗側のボタンに存在しない案内への参照を付けない。
		await expect(
			page.getByRole( 'button', { name: '予約に進む', exact: true } )
		).not.toHaveAttribute( 'aria-describedby' );
		await page
			.getByRole( 'button', { name: '予約に進む', exact: true } )
			.click();
		// @step 会員名を検索して選ぶ。
		// @check 選択した会員の残数と別タブで開くリンクを確認できる。
		await page.locator( '#vkbm-ticket-member' ).fill( login );
		await page.getByRole( 'button', { name: new RegExp( login ) } ).click();
		await expect(
			page
				.locator( `a[href*="member=${ member }"][target="_blank"]` )
				.first()
		).toBeVisible();
	} );
	// @title 予約投稿の拒否後にメニューと日時を直して公開できる
	test( '予約投稿を断られた編集画面から公開をやり直せる', async ( {
		page,
	} ) => {
		await loginAsAdmin( page );
		await page.goto( '/wp-admin/post-new.php?post_type=vkbm_booking' );
		await page.locator( '#vkbm-booking-allow-service-change' ).check();
		await page
			.locator( '#vkbm-booking-service' )
			.selectOption( String( menu ) );
		await page.locator( '#vkbm-booking-date' ).fill( '2099-01-12' );
		await page
			.locator( '[name="vkbm_booking[start_time]"]' )
			.fill( '10:00' );
		await page.locator( '[name="vkbm_booking[end_time]"]' ).fill( '11:00' );
		// 取消状態で回数を使わず、公開日時の修正操作だけを確認する。
		await page
			.locator( '#vkbm-booking-status' )
			.selectOption( 'cancelled' );
		await page.locator( '.edit-timestamp' ).click();
		await page.locator( '#aa' ).fill( '2099' );
		await page.locator( '.save-timestamp' ).click();
		await page.locator( '#publish' ).click();
		await expect(
			page.locator( '.notice-error' ).filter( { hasText: '公開日時' } )
		).toBeVisible();
		// @check 拒否通知は画面上の公開欄と日時の編集を案内する。
		await expect( page.locator( '.notice-error' ) ).toContainText(
			'「公開」欄の日時の「編集」'
		);
		await expect( page.locator( '.notice-error' ) ).toContainText(
			'予約詳細の欄には、入力した値を表示しています。'
		);
		await expect( page.locator( '#vkbm-booking-service' ) ).toBeEnabled();
		await expect( page.locator( '#vkbm-booking-service' ) ).toHaveValue(
			String( menu )
		);
		await page.locator( '.edit-timestamp' ).click();
		await page.locator( '#aa' ).fill( '2020' );
		await page.locator( '.save-timestamp' ).click();
		await page.locator( '#publish' ).click();
		await expect( page.locator( '#post-status-display' ) ).toContainText(
			/公開済み|Published/
		);
	} );

	// @title キャンセルで回数が戻り取り直せることと予約日の範囲を確認する（#1342）
	test( '同じ月の日付へ変更し、キャンセルした回数でもう一度予約できる', async ( {
		page,
	} ) => {
		await loginAsAdmin( page );
		const id = Number(
			wpEvalPhp(
				`global $wpdb; echo $wpdb->get_var("SELECT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id=${ grant } AND kind='consume' ORDER BY id LIMIT 1");`
			).trim()
		);
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		const date = page.locator( '#vkbm-booking-date' );
		const original = await date.inputValue();
		const month = original.slice( 0, 7 );
		// @check 範囲外の手入力では直下に理由が出て、同月へ戻すと解消する。
		await expect( date ).not.toHaveAttribute( 'readonly', '' );
		await date.fill( `${ Number( original.slice( 0, 4 ) ) + 1 }-01-01` );
		await expect( page.locator( '#vkbm-ticket-date-error' ) ).toBeVisible();
		// @check スマホの更新ボタンから、日付欄とエラーへ戻れる。
		await page.setViewportSize( { width: 375, height: 812 } );
		await page.emulateMedia( { reducedMotion: 'reduce' } );
		await page.locator( '#publish' ).click();
		await expect( date ).toBeFocused();
		await expect( date ).toBeInViewport();
		await expect(
			page.locator( '#vkbm-ticket-date-error' )
		).toBeInViewport();
		// @check 先行する必須欄が不正な場合は、その欄のフォーカスを優先する。
		await page
			.locator( '#title' )
			.evaluate( ( el: HTMLInputElement ) =>
				el.setCustomValidity( 'Required' )
			);
		await page.locator( '#publish' ).click();
		await expect( page.locator( '#title' ) ).toBeFocused();
		await page
			.locator( '#title' )
			.evaluate( ( el: HTMLInputElement ) => el.setCustomValidity( '' ) );
		await page.setViewportSize( { width: 1280, height: 900 } );
		await date.fill(
			`${ month }-${ original.endsWith( '15' ) ? '16' : '15' }`
		);
		await expect( page.locator( '#vkbm-ticket-date-error' ) ).toBeHidden();
		await page.locator( '#publish' ).click();
		await expect( page.locator( '.notice-error' ) ).toHaveCount( 0 );
		// @step キャンセルで1回戻し、元のチケットから再消費する。
		const remaining = () =>
			Number(
				wpEvalPhp(
					`global $wpdb; $g=$wpdb->get_row('SELECT * FROM '.$wpdb->prefix.'vkbm_ticket_grants WHERE id=${ grant }',ARRAY_A); $g['movements']=$wpdb->get_results('SELECT * FROM '.$wpdb->prefix.'vkbm_ticket_movements WHERE grant_id=${ grant }',ARRAY_A); echo \\VKBookingManager\\Tickets\\Ticket_Grants::balance($g,'${ original }')['remaining'];`
				).trim()
			);
		const before = remaining();
		await page
			.locator( '#vkbm-booking-status' )
			.selectOption( 'cancelled' );
		await expect(
			page.locator( '#vkbm-booking-status + [role="status"]' )
		).toContainText( '1回分が戻ります' );
		await page.locator( '#publish' ).click();
		expect( remaining() ).toBe( before + 1 );
		await page.context().clearCookies();
		await page.goto( '/wp-login.php' );
		await page.locator( '#user_login' ).fill( login );
		await page.locator( '#user_pass' ).fill( password );
		await page.locator( '#wp-submit' ).click();
		await page.goto( `/booking/?menu_id=${ menu }` );
		await openBookingMonth( page );
		await selectSlot( page );
		await page
			.getByRole( 'button', { name: '予約に進む', exact: true } )
			.click();
		await expect( page.locator( '.vkbm-confirm__summary' ) ).toBeVisible();
		await checkConfirmConsents( page );
		await page
			.getByRole( 'button', { name: 'この内容で予約する', exact: true } )
			.click();
		await expect( page.locator( '.vkbm-confirm__complete' ) ).toBeVisible();
		expect( remaining() ).toBe( before );
	} );

	// @title マイページのチケットを狭い幅で表示し、遅い取得中も予約をキャンセルできる（#1343）
	test( 'チケットの通信と予約一覧を独立させる', async ( { page } ) => {
		await loginAsAdmin( page, login, password );
		let releaseTickets: () => void = () => {};
		let started: () => void = () => {};
		const requestStarted = new Promise< void >( ( resolve ) => {
			started = resolve;
		} );
		const pending = new Promise< void >( ( resolve ) => {
			releaseTickets = resolve;
		} );
		await page.route( '**/vkbm/v1/my-tickets**', async ( route ) => {
			started();
			await pending;
			await route.fulfill( {
				json: [
					{
						id: 1,
						name: '長いチケット名が折り返されても残り回数と有効期限を確認できるコース',
						state: 'active',
						starts_on: null,
						expires_on: null,
						ends_on: null,
						granted_on: null,
						periods: [ { month: null, remaining: null } ],
					},
				],
			} );
		} );
		await page.route( '**/vkbm/v1/my-bookings**', async ( route ) => {
			await route.fulfill( {
				json:
					route.request().method() === 'POST'
						? {}
						: [
								{
									id: 100,
									status: 'confirmed',
									can_cancel: true,
									start_at: '2099-01-10 10:00:00',
									end_at: '2099-01-10 11:00:00',
									menu_name: 'Course',
								},
						  ],
			} );
		} );
		await page.setViewportSize( { width: 375, height: 900 } );
		await page.goto( `/booking/?menu_id=${ menu }&vkbm_auth=bookings` );
		await requestStarted;
		// @check チケットの初回取得中でも一覧とキャンセルを操作できる。
		await expect( page.locator( '.vkbm-my-tickets' ) ).toHaveCount( 0 );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.locator( '.vkbm-confirm__cancel-button' ).click();
		await expect( page.locator( '.vkbm-alert__success' ) ).toBeVisible();
		releaseTickets();
		const tickets = page.locator( '.vkbm-my-tickets' );
		await expect( tickets.getByRole( 'heading', { level: 3 } ) ).toHaveText(
			'チケット'
		);
		await expect( tickets ).toContainText( '無制限' );
		// @check 長い名前でも横にはみ出さず、チケット欄へフォーカスを移さない。
		expect(
			await page.evaluate(
				() => document.documentElement.scrollWidth <= window.innerWidth
			)
		).toBe( true );
		expect(
			await tickets.evaluate( ( element ) =>
				element.contains( document.activeElement )
			)
		).toBe( false );
	} );

	// 実際のフォーカス保持と親の gap による余白はブラウザで確認する。
	for ( const empty of [ false, true ] ) {
		// @title チケットの再読み込み中と完了後のフォーカスを維持する（#1343）
		test( `チケット再試行のフォーカス（${
			empty ? '0件' : '成功'
		}）`, async ( { page } ) => {
			await loginAsAdmin( page, login, password );
			let attempt = 0;
			let release: () => void = () => {};
			await page.route( '**/vkbm/v1/my-tickets**', async ( route ) => {
				attempt++;
				if ( attempt === 2 ) {
					await new Promise< void >( ( resolve ) => {
						release = resolve;
					} );
				}
				if ( attempt <= 2 ) {
					await route.fulfill( {
						status: 503,
						json: { code: 'ticket_unavailable' },
					} );
				} else {
					await route.fulfill( {
						json: empty
							? []
							: [
									{
										id: 1,
										name: 'Ticket',
										state: 'active',
										periods: [
											{ month: null, remaining: 2 },
										],
									},
							  ],
					} );
				}
			} );
			await page.goto( `/booking/?menu_id=${ menu }&vkbm_auth=bookings` );
			const retry = page.getByRole( 'button', {
				name: 'チケットの状況を再読み込み',
			} );
			await retry.focus();
			await retry.press( 'Enter' );
			// @check 再取得中はフォーカスとボタンを保持し、再失敗しても失わない。
			await expect( retry ).toHaveAttribute( 'aria-disabled', 'true' );
			await expect( retry ).toBeFocused();
			await expect.poll( () => attempt ).toBe( 2 );
			release();
			await expect( retry ).toHaveAttribute( 'aria-disabled', 'false' );
			await expect( retry ).toBeFocused();
			await retry.press( 'Enter' );
			if ( empty ) {
				await expect( page.locator( '.vkbm-my-tickets' ) ).toHaveCount(
					0
				);
				await expect(
					page.locator( '.vkbm-user-section__panel' )
				).toBeFocused();
				// @check 通知領域が存在しても親の gap に余白を増やさない。
				const shift = await page
					.locator( '.visually-hidden[aria-live="off"]' )
					.evaluate( ( status ) => {
						const next = status.nextElementSibling!;
						const before = next.getBoundingClientRect().top;
						( status as HTMLElement ).style.display = 'none';
						return next.getBoundingClientRect().top - before;
					} );
				expect( shift ).toBe( 0 );
			} else {
				await expect(
					page.locator( '.vkbm-my-tickets h3' )
				).toBeFocused();
			}
		} );
	}

	// @title キャンセル完了の案内と予約一覧をPC・スマホで区切る（#1342）
	test( '案内と一覧の間隔は見出しとカードの間隔より広い', async ( {
		page,
	}, testInfo ) => {
		await loginAsAdmin( page, login, password );
		// 描画とフォーカスだけを検証するため、APIの予約を固定する。
		await page.route( '**/vkbm/v1/my-bookings**', async ( route ) => {
			await route.fulfill( {
				json:
					route.request().method() === 'POST'
						? {}
						: [ 1, 2 ].map( ( id ) => ( {
								id,
								status: 'confirmed',
								can_cancel: true,
								start_at: '2099-01-10 10:00:00',
								end_at: '2099-01-10 11:00:00',
								menu_name: 'Course',
						  } ) ),
			} );
		} );
		await page.goto( `/booking/?menu_id=${ menu }&vkbm_auth=bookings` );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.locator( '.vkbm-confirm__cancel-button' ).first().click();
		await expect( page.locator( '.vkbm-alert__success' ) ).toBeVisible();
		for ( const width of [ 1280, 375 ] ) {
			await page.setViewportSize( { width, height: 900 } );
			const gaps = await page
				.locator(
					'.vkbm-confirm--upcoming > .vkbm-confirm__group-title'
				)
				.evaluate( ( title ) => {
					const notice = document.querySelector(
						'.vkbm-alert__success'
					)!;
					const card = title.nextElementSibling!;
					const style = getComputedStyle( title );
					// Canvasの字面の上下端でハーフレディングを除く。
					const canvas = document.createElement( 'canvas' );
					const context = canvas.getContext( '2d' )!;
					context.font = `${ style.fontWeight } ${ style.fontSize } ${ style.fontFamily }`;
					const metrics = context.measureText(
						title.textContent!.trim()
					);
					const box = title.getBoundingClientRect();
					const baseline =
						box.top +
						( box.height -
							metrics.fontBoundingBoxAscent -
							metrics.fontBoundingBoxDescent ) /
							2 +
						metrics.fontBoundingBoxAscent;
					return {
						outside:
							baseline -
							metrics.actualBoundingBoxAscent -
							notice.getBoundingClientRect().bottom,
						inside:
							card.getBoundingClientRect().top -
							baseline -
							metrics.actualBoundingBoxDescent,
					};
				} );
			console.log(
				`R3 width=${ width } alert-to-heading=${ gaps.outside } heading-to-card=${ gaps.inside }`
			);
			expect( gaps.outside ).toBeGreaterThan( gaps.inside + 12 );
			await page.screenshot( {
				path: testInfo.outputPath( `spacing-${ width }.png` ),
			} );
		}
	} );

	test( '終了前にキャンセル対象を確認し、終了と同時に予約が取り消される', async ( {
		page,
	} ) => {
		await loginAsAdmin( page );
		// @step 使用履歴のある会員を開き、すぐに取り消す操作を選ぶ。
		// @check キャンセル対象と、元に戻しても予約が戻らない説明が出る。
		await page.goto(
			`/wp-admin/edit.php?post_type=vkbm_service_menu&page=vkbm-member-tickets&member=${ member }`
		);
		const end = page.locator(
			`details[data-grant-id="${ grant }"] summary`
		);
		await expect( end ).toHaveClass( /\bbutton\b/ );
		await end.click();
		await expect( page.getByRole( 'dialog' ) ).toBeVisible();
		await page
			.getByRole( 'dialog' )
			.locator( 'input[value=cancel]' )
			.check();
		await expect( page.getByRole( 'dialog' ) ).toContainText( '予約' );
		await page
			.getByRole( 'dialog' )
			.locator( 'input[type=submit]' )
			.click();
		const statuses = wpEvalPhp(
			`global $wpdb; $ids=$wpdb->get_col("SELECT booking_id FROM {$wpdb->prefix}vkbm_ticket_movements WHERE grant_id=${ grant } AND kind='consume'"); foreach($ids as $id){ echo get_post_meta($id,'_vkbm_booking_status',true).' '; }`
		);
		expect(
			statuses
				.trim()
				.split( /\s+/ )
				.every( ( value ) => value === 'cancelled' )
		).toBeTruthy();
	} );
} );
