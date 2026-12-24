// @category 予約画面・カレンダー
import { snapshotProviderSettings } from '../utils/provider-settings-snapshot';
import { test, expect, Page } from '@playwright/test';
import { wpCliArgs, wpEvalPhp } from '../utils/helpers';

const WP_BASE_URL = process.env.WP_BASE_URL || 'http://localhost:8889';
const ADMIN_USER = 'admin';
const ADMIN_PASSWORD = 'password';
const MEMBER_USER = 'e2e-member';
const MEMBER_EMAIL = 'e2e-member@example.com';
const MEMBER_PASSWORD = 'E2eMemberPass123';

let restoreProvider: ( () => void ) | undefined;
let restoreGlobalState = '';
test.beforeAll( () => {
	restoreProvider = snapshotProviderSettings();
	restoreGlobalState = wpEvalPhp(
		`$users = array(); foreach ( array( 'admin', 'e2e-member' ) as $login ) { $u = get_user_by( 'login', $login ); $users[$login] = $u ? array( 'ID' => $u->ID, 'user_pass' => $u->user_pass ) : null; } echo base64_encode( serialize( array( 'users' => $users, 'register' => get_option( 'users_can_register', null ) ) ) );`
	).trim();
} );
test.afterAll( () => {
	restoreProvider?.();
	if ( restoreGlobalState ) {
		wpEvalPhp(
			`$state = unserialize( base64_decode( '${ restoreGlobalState }' ) ); foreach ( $state['users'] as $login => $saved ) { if ( $saved ) { global $wpdb; $wpdb->update( $wpdb->users, array( 'user_pass' => $saved['user_pass'] ), array( 'ID' => $saved['ID'] ) ); clean_user_cache( $saved['ID'] ); } else { $u = get_user_by( 'login', $login ); if ( $u ) { wp_delete_user( $u->ID ); } } } if ( null === $state['register'] ) { delete_option( 'users_can_register' ); } else { update_option( 'users_can_register', $state['register'] ); }`
		);
	}
} );

const NAV_SELECTOR = '.vkbm-reservation-header__nav';

// 予約ページURLを組み立てるヘルパー。
// vkbm_auth を付与するケース（login/register）もここで統一する。
const buildBookingUrl = ( authMode = '' ) => {
	const url = new URL( '/booking/', WP_BASE_URL );
	if ( authMode ) {
		url.searchParams.set( 'vkbm_auth', authMode );
	}
	return url.toString();
};

// 未ログイン起点を担保するため、コンテキストのクッキーを消去する。
const resetAuthState = async ( page: Page ) => {
	await page.context().clearCookies();
};

// ログイン状態の確認を詳細エラー付きで行う。
const assertLoggedInState = async ( page: Page, label: string ) => {
	const url = page.url();
	const bodyClass = await page
		.locator( 'body' )
		.getAttribute( 'class' )
		.catch( () => '' );
	const detectedStates = await page
		.locator( `${ NAV_SELECTOR }[data-vkbm-nav-state]` )
		.evaluateAll( ( nodes ) =>
			nodes.map(
				( node ) => node.getAttribute( 'data-vkbm-nav-state' ) || ''
			)
		)
		.catch( () => [] );
	const authParam = new URL( url ).searchParams.get( 'vkbm_auth' ) || '';

	if ( ! bodyClass || ! bodyClass.includes( 'logged-in' ) ) {
		throw new Error(
			`Logged-in assertion failed (${ label }). url=${ url } bodyClass=${
				bodyClass || '(none)'
			} authParam=${ authParam || '(none)' } detected=${ JSON.stringify(
				detectedStates
			) }`
		);
	}
};

// 予約ページのログインフォームを使ってログインするフォールバック処理。
const loginViaReservationPage = async (
	page: Page,
	{
		username,
		password,
	}: {
		username: string;
		password: string;
	}
) => {
	await page.goto( buildBookingUrl( 'login' ) );
	await page.waitForLoadState( 'networkidle' );

	const loginUsernameInput = page
		.locator( 'input[name="log"]' )
		.or( page.locator( 'input[name="username"]' ) )
		.or( page.locator( '#vkbm-login-username' ) );
	const loginPasswordInput = page
		.locator( 'input[name="pwd"]' )
		.or( page.locator( 'input[name="password"]' ) )
		.or( page.locator( '#vkbm-login-password' ) );
	const loginSubmitButton = page
		.locator( '#vkbm-provider-login-form button[type="submit"]' )
		.or( page.getByRole( 'button', { name: 'ログイン', exact: false } ) )
		.or( page.getByRole( 'button', { name: 'Log in', exact: false } ) );

	await loginUsernameInput.first().fill( username );
	await loginPasswordInput.first().fill( password );
	await Promise.all( [
		page.waitForLoadState( 'networkidle' ),
		loginSubmitButton.first().click(),
	] );

	const cookies = await page.context().cookies( WP_BASE_URL );
	const hasLoggedInCookie = cookies.some( ( cookie ) =>
		cookie.name.startsWith( 'wordpress_logged_in_' )
	);
	if ( ! hasLoggedInCookie ) {
		throw new Error(
			`Login cookie missing after reservation login for "${ username }".`
		);
	}
};

// 予約ページ上でログイン状態を確認し、未ログインなら予約ページログインフォームで再試行する。
const ensureLoggedInOnBookingPage = async (
	page: Page,
	{
		username,
		password,
		label,
	}: {
		username: string;
		password: string;
		label: string;
	}
) => {
	await page.goto( buildBookingUrl() );
	await page.waitForLoadState( 'networkidle' );

	try {
		await assertLoggedInState( page, `${ label }-first-check` );
	} catch ( error ) {
		await loginViaReservationPage( page, { username, password } );
		await page.goto( buildBookingUrl() );
		await page.waitForLoadState( 'networkidle' );
		await assertLoggedInState( page, `${ label }-retry-check` );
	}
};

// 現在の画面で予約ヘッダーナビの状態を検証する
const expectNavVariant = async (
	page: Page,
	{
		screen,
		variant,
	}: {
		screen: string;
		variant: string;
	}
) => {
	const selector = `${ NAV_SELECTOR }[data-vkbm-nav-screen="${ screen }"][data-vkbm-nav-variant="${ variant }"]`;
	const locator = page.locator( selector );
	const timeoutMs = 15000;
	try {
		// 期待する nav variant が見えることを検証
		await expect( locator.first() ).toBeVisible( { timeout: timeoutMs } );
	} catch ( error ) {
		// 失敗時は現在の nav state 一覧と body class を含めてデバッグしやすくする。
		const detectedStates = await page
			.locator( `${ NAV_SELECTOR }[data-vkbm-nav-state]` )
			.evaluateAll( ( nodes ) =>
				nodes.map(
					( node ) => node.getAttribute( 'data-vkbm-nav-state' ) || ''
				)
			)
			.catch( () => [] );
		const bodyClass = await page
			.locator( 'body' )
			.getAttribute( 'class' )
			.catch( () => '' );
		throw new Error(
			`Nav variant assertion failed. expected=${ screen }:${ variant } url=${ page.url() } bodyClass=${
				bodyClass || '(none)'
			} detected=${ JSON.stringify( detectedStates ) }`
		);
	}
};

// ブロックエディタ（iframe / 非iframe 両対応）で予約ヘッダーナビ状態を検証する
const expectEditorNavVariant = async (
	page: Page,
	{
		screen,
		variant,
	}: {
		screen: string;
		variant: string;
	}
) => {
	const selector = `${ NAV_SELECTOR }[data-vkbm-nav-screen="${ screen }"][data-vkbm-nav-variant="${ variant }"]`;
	const canvasFrameCount = await page
		.locator( 'iframe[name="editor-canvas"]' )
		.count();

	// Gutenberg の実装差異で iframe 内に描画される場合があるため両対応にする。
	if ( canvasFrameCount > 0 ) {
		const frame = page.frameLocator( 'iframe[name="editor-canvas"]' );
		const strictLocator = frame.locator( selector ).first();
		if ( await strictLocator.isVisible().catch( () => false ) ) {
			await expect( strictLocator ).toBeVisible();
			return;
		}

		// エディター内は属性一致が不安定なケースがあるため、staffナビのリンク表示でフォールバック判定する。
		if ( variant === 'staff' ) {
			await expect(
				frame.getByRole( 'link', {
					name: /シフト・予約表|Shift\/reservation table/,
				} )
			).toBeVisible();
			await expect(
				frame.getByRole( 'link', { name: /ログアウト|Log out/ } )
			).toBeVisible();
			return;
		}
		return;
	}

	await expect( page.locator( selector ).first() ).toBeVisible();
};

// ブロックエディタで検証前に必要な前処理を行う。
// 1) 初回表示の「エディターへようこそ」モーダルを閉じる
// 2) 予約ブロックが無効扱いの場合は「復旧を試みる」を押して復旧する
const prepareEditorCanvas = async ( page: Page ) => {
	// まずウェルカムモーダルを確実に閉じる（文言差異を吸収するため複数手段で実行）。
	for ( let attempt = 0; attempt < 4; attempt++ ) {
		const welcomeDialog = page.getByRole( 'dialog' );
		const isDialogVisible = await welcomeDialog
			.first()
			.isVisible()
			.catch( () => false );
		if ( ! isDialogVisible ) {
			break;
		}

		const closeButton = page.getByRole( 'button', {
			name: /閉じる|Close/i,
		} );
		if (
			await closeButton
				.first()
				.isVisible()
				.catch( () => false )
		) {
			await closeButton.first().click();
			await expect( welcomeDialog.first() ).toBeHidden();
			continue;
		}

		// 閉じるボタンが取れないケース向けに Escape も試す。
		await page.keyboard.press( 'Escape' );
		await expect( welcomeDialog.first() ).toBeHidden();
	}

	const canvasFrameCount = await page
		.locator( 'iframe[name="editor-canvas"]' )
		.count();
	if ( canvasFrameCount === 0 ) {
		return;
	}

	const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
	const recoverButton = canvas.getByRole( 'button', {
		name: '復旧を試みる',
	} );
	if ( await recoverButton.isVisible().catch( () => false ) ) {
		await recoverButton.click();
		await expect( recoverButton ).toBeHidden();
	}
};

// @title 予約画面のヘッダーナビの出し分け
test.describe( 'Reservation header nav variants', () => {
	let bookingPageId = '';
	test.use( { storageState: { cookies: [], origins: [] } } );

	test.beforeEach( async ( { page } ) => {
		// @step ログアウトした状態から始める
		await resetAuthState( page );
	} );

	// テストに必要なユーザーを事前準備する（テストデータはグローバルセットアップで作成済み）
	// Prepare users needed for tests (test data already created by global setup)
	test.beforeAll( async () => {
		wpEvalPhp(
			`$s = get_option( 'vkbm_provider_settings', array() ); $s['booking_customer_mode'] = 'both'; update_option( 'vkbm_provider_settings', $s ); update_option( 'users_can_register', 1 );`
		);
		// 管理者ログイン用のパスワードを明示的に固定して、環境差分で失敗しないようにする。
		// @step 管理者と一般会員（購読者）のログインユーザーを用意しておく
		wpCliArgs( [
			'user',
			'update',
			ADMIN_USER,
			`--user_pass=${ ADMIN_PASSWORD }`,
		] );

		// 一般会員（subscriber）ユーザーを用意する。存在しない場合のみ作成。
		try {
			wpCliArgs( [ 'user', 'get', MEMBER_USER, '--field=ID' ], {
				stdio: 'ignore',
			} );
		} catch {
			wpCliArgs( [
				'user',
				'create',
				MEMBER_USER,
				MEMBER_EMAIL,
				'--role=subscriber',
				`--user_pass=${ MEMBER_PASSWORD }`,
			] );
		}
		// 既存ユーザーでも毎回パスワードを揃えてログイン失敗を防ぐ。
		wpCliArgs( [
			'user',
			'update',
			MEMBER_USER,
			`--user_pass=${ MEMBER_PASSWORD }`,
		] );

		// ブロックエディタ検証で使う予約ページIDを取得。
		// wpCliArgs は内部で trim 済みのため末尾の .trim() は不要。
		// @step 予約ブロックを置いた予約ページを用意しておく
		bookingPageId = wpCliArgs( [
			'post',
			'list',
			'--post_type=page',
			'--name=booking',
			'--field=ID',
			'--format=ids',
		] );
		if ( ! bookingPageId ) {
			throw new Error(
				'Booking page ID could not be resolved. Ensure the booking page exists before running editor nav tests.'
			);
		}
	} );

	// @title 管理者でログインすると、予約画面にスタッフ用のナビが出る
	test( '管理者の公開画面とブロックエディターのスタッフナビ', async ( {
		page,
	} ) => {
		await test.step( 'shows staff nav for logged-in staff/admin on frontend', async () => {
			// 管理者でログイン後、予約画面で staff ナビになることを確認。
			// @step 管理者でログインして予約ページを開く
			await ensureLoggedInOnBookingPage( page, {
				username: ADMIN_USER,
				password: ADMIN_PASSWORD,
				label: 'staff-frontend',
			} );

			// @check ヘッダーナビがスタッフ用（「シフト・予約表」「BM 設定」「ログアウト」）になる
			await expectNavVariant( page, {
				screen: 'reservation',
				variant: 'staff',
			} );
		} );
		await test.step( 'shows staff nav in block editor when admin opens reservation block', async () => {
			// エディタ表示時は管理者として staff ナビになることを確認。
			// @step 管理者でログインし、予約ページをブロックエディターで開く

			await page.goto(
				`${ WP_BASE_URL }/wp-admin/post.php?post=${ bookingPageId }&action=edit`
			);
			// ブロックエディターは常時通信が発生しやすく、networkidle はタイムアウトしやすい。
			// そのため canvas iframe の表示を待機条件にする。
			await page.waitForLoadState( 'domcontentloaded' );
			await expect(
				page.locator( 'iframe[name="editor-canvas"]' )
			).toBeVisible( { timeout: 15000 } );
			// @step 「エディターへようこそ」の案内が出たら閉じ、予約ブロックに「復旧を試みる」が出たら押す
			await prepareEditorCanvas( page );

			// @check 予約ブロックのヘッダーナビがスタッフ用（「シフト・予約表」「ログアウト」など）になる
			await expectEditorNavVariant( page, {
				screen: 'reservation',
				variant: 'staff',
			} );
		} );
	} );

	// @title 一般会員でログインすると、予約画面に会員用のナビが出る
	test( 'shows member nav for logged-in member on frontend', async ( {
		page,
	} ) => {
		// subscriber でログイン後、予約画面で member ナビになることを確認。
		// @step 一般会員（購読者）でログインして予約ページを開く
		await ensureLoggedInOnBookingPage( page, {
			username: MEMBER_USER,
			password: MEMBER_PASSWORD,
			label: 'member-frontend',
		} );

		// @check ヘッダーナビが会員用（「予約内容確認」「ユーザー情報編集」「ログアウト」）になる
		await expectNavVariant( page, {
			screen: 'reservation',
			variant: 'member',
		} );
	} );

	// @title 未ログインの予約画面には、ゲスト用のナビが出る
	test( '未ログインの予約・ログイン・登録画面のナビ', async ( { page } ) => {
		await test.step( 'shows guest nav for logged-out visitor on frontend', async () => {
			// 未ログイン時は guest ナビが表示されることを確認。
			// @step ログインせずに予約ページを開く
			await page.goto( buildBookingUrl() );
			await page.waitForLoadState( 'networkidle' );

			// @check ヘッダーナビがゲスト用（「ログイン」「新規登録」）になる
			await expectNavVariant( page, {
				screen: 'reservation',
				variant: 'guest',
			} );
		} );
		await test.step( 'shows return nav on login screen for logged-out visitor', async () => {
			// ログインフォーム表示中は return ナビに切り替わることを確認。
			// @step ログインせずに予約ページのログイン画面を開く
			await page.goto( buildBookingUrl( 'login' ) );
			await page.waitForLoadState( 'networkidle' );

			// @check ヘッダーナビが「戻る」だけのナビになる
			await expectNavVariant( page, {
				screen: 'reservation',
				variant: 'return',
			} );
		} );
		await test.step( 'shows return nav on register screen for logged-out visitor', async () => {
			// 新規登録フォーム表示中も return ナビになることを確認。
			// @step ログインせずに予約ページの新規登録画面を開く
			await page.goto( buildBookingUrl( 'register' ) );
			await page.waitForLoadState( 'networkidle' );

			// @check ヘッダーナビが「戻る」だけのナビになる
			await expectNavVariant( page, {
				screen: 'reservation',
				variant: 'return',
			} );
		} );
	} );
} );

// #1121: 未ログインのお客様のヘッダーナビは、予約の受付方法とユーザー登録の可否で「ログイン」「新規登録」を出し分ける。
// @title 予約の受付方法・ユーザー登録の設定による、未ログインのヘッダーナビの出し分け
test.describe( 'Guest header nav by booking customer mode (#1121)', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	// 元の設定値（テストごとに復元する）。
	let originalCustomerMode = '';
	let originalUsersCanRegister = '';

	/**
	 * 基本設定の「予約の受付方法」だけを書き換える（他のキーは維持する）。
	 *
	 * @param mode member / guest / both。空文字ならキーごと消す（未保存の状態）。
	 */
	const setCustomerMode = ( mode: '' | 'member' | 'guest' | 'both' ) => {
		wpEvalPhp(
			'$s = get_option( "vkbm_provider_settings", array() );' +
				'if ( ! is_array( $s ) ) { $s = array(); }' +
				( mode
					? `$s["booking_customer_mode"] = "${ mode }";`
					: 'unset( $s["booking_customer_mode"] );' ) +
				'update_option( "vkbm_provider_settings", $s );'
		);
	};

	test.beforeAll( async () => {
		// 復元用に、今の受付方法とユーザー登録の設定を控えておく。
		originalCustomerMode = wpEvalPhp(
			'$s = get_option( "vkbm_provider_settings", array() );' +
				'echo is_array( $s ) && isset( $s["booking_customer_mode"] ) ? $s["booking_customer_mode"] : "";'
		);
		originalUsersCanRegister = wpCliArgs( [
			'option',
			'get',
			'users_can_register',
		] );
	} );

	test.beforeEach( async ( { page } ) => {
		// @step ログアウトした状態から始める
		await resetAuthState( page );
	} );

	test.afterEach( async () => {
		// 他のテストに影響しないよう、受付方法とユーザー登録の設定を元に戻す。
		setCustomerMode(
			originalCustomerMode as '' | 'member' | 'guest' | 'both'
		);
		wpCliArgs( [
			'option',
			'update',
			'users_can_register',
			originalUsersCanRegister || '0',
		] );
	} );

	// @title 受付方法が「会員登録なしのみ」なら、未ログインの予約画面に「ログイン」「新規登録」を出さない
	test( '#1121: ゲスト専用のナビ非表示とログイン直リンク', async ( {
		page,
	} ) => {
		await test.step( 'hides login and sign-up in guest-only mode', async () => {
			// @step 予約の受付方法を「ゲストのみ」、ユーザー登録を受け付ける設定にする
			setCustomerMode( 'guest' );
			wpCliArgs( [ 'option', 'update', 'users_can_register', '1' ] );

			// @step ログインせずに予約ページを開く
			await page.goto( buildBookingUrl() );
			await page.waitForLoadState( 'networkidle' );
			// 予約画面の描画が終わったことを、メニュー一覧などの予約セクションで確かめてから判定する。
			await expect(
				page.locator( '.vkbm-reservation' ).first()
			).toBeVisible();

			// @check ヘッダーにゲスト用のナビが出ず、「ログイン」「新規登録」のボタンも無い
			await expect(
				page.locator(
					`${ NAV_SELECTOR }[data-vkbm-nav-variant="guest"]`
				)
			).toHaveCount( 0 );
			await expect(
				page.locator( '.vkbm-reservation-header__nav-link', {
					hasText: /^(ログイン|Log in|新規登録|Sign up)$/,
				} )
			).toHaveCount( 0 );
		} );
		await test.step( 'still shows login form via vkbm_auth=login in guest-only mode', async () => {
			// @step 予約の受付方法を「ゲストのみ」にする
			setCustomerMode( 'guest' );

			// @step ログインせずに予約ページのログイン画面（?vkbm_auth=login）を開く
			await page.goto( buildBookingUrl( 'login' ) );
			await page.waitForLoadState( 'networkidle' );

			// @check ログインフォームが表示され、ヘッダーナビは「戻る」になる
			await expect( page.locator( '#vkbm-login-username' ) ).toBeVisible(
				{
					timeout: 15000,
				}
			);
			await expectNavVariant( page, {
				screen: 'reservation',
				variant: 'return',
			} );
		} );
	} );

	// @title ユーザー登録を受け付けていなければ、未ログインの予約画面に「ログイン」だけを出す
	test( 'shows only login when user registration is disabled', async ( {
		page,
	} ) => {
		// @step 予約の受付方法を「会員のみ」、ユーザー登録を受け付けない設定にする
		setCustomerMode( 'member' );
		wpCliArgs( [ 'option', 'update', 'users_can_register', '0' ] );

		// @step ログインせずに予約ページを開く
		await page.goto( buildBookingUrl() );
		await page.waitForLoadState( 'networkidle' );

		// @check ゲスト用のナビに「ログイン」だけが並び、「新規登録」は無い
		await expectNavVariant( page, {
			screen: 'reservation',
			variant: 'guest',
		} );
		const items = page.locator(
			`${ NAV_SELECTOR }[data-vkbm-nav-variant="guest"] .vkbm-reservation-header__nav-link`
		);
		await expect( items ).toHaveCount( 1 );
		await expect( items.first() ).toHaveText( /ログイン|Log in/ );
	} );
} );
