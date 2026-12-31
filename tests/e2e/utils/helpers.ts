/**
 * @file
 * 予約フロント e2e で実機検証済みの恒久的な注意点（セレクタ・トランジェントキャッシュ・
 * シフト seeding 範囲・nonce 必須の落とし穴など）は `docs/ai-skills/skills/e2e.md` に
 * まとめてある。新しく予約フロント e2e を書く前に必ず参照すること。
 */

import { execFileSync, ExecFileSyncOptions } from 'child_process';
import { existsSync } from 'fs';
import { userInfo } from 'os';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * e2e が利用するテスト用 wp-env 設定ファイル。
 * wp-env v11 では開発用と同一設定での tests 環境同時起動が非推奨のため、
 * テスト専用の .wp-env-tests.json（ポート 8889）を --config で指定し、
 * その cli コンテナに対して WP-CLI を実行する。開発用環境（8888）と分離する。
 * Test-only wp-env config used by e2e. Under wp-env v11 the legacy combined
 * tests environment is deprecated, so we target a dedicated config file
 * (.wp-env-tests.json, port 8889) via --config, separated from development.
 * Override the config path with WP_ENV_TESTS_CONFIG if needed.
 */
const WP_ENV_TESTS_CONFIG =
	process.env.WP_ENV_TESTS_CONFIG || '.wp-env-tests.json';

/**
 * WP-CLI の実行方式。
 * - docker: wp-env が作った docker-compose.yml を使い、docker compose exec で cli コンテナに直接入る
 * - wp-env: npx wp-env run を経由する（従来の方式）
 */
type WpCliRunner =
	| { kind: 'docker'; composeFile: string; hostUidGid: string }
	| { kind: 'wp-env' };

/**
 * このプロセスで決めた WP-CLI の実行方式。
 * global-setup と各 worker は別プロセスのため、それぞれ最初の呼び出しで 1 回だけ決める。
 */
let resolvedWpCliRunner: WpCliRunner | undefined;

/**
 * wp-env 自身の設定読み込み（loadConfig）で docker-compose.yml の絶対パスを求め、標準出力に書くスクリプト。
 * loadConfig は非同期のため、同期関数の wpCliArgs から使えるよう別プロセスの Node.js で実行する。
 * process.argv[ 1 ] には --config に渡す設定ファイル名が入る。
 */
const RESOLVE_COMPOSE_FILE_SCRIPT = `
const path = require( 'path' );
require( '@wordpress/env/lib/config' )
	.loadConfig( path.resolve( '.' ), process.argv[ 1 ] )
	.then( ( config ) => process.stdout.write( config.dockerComposeConfigPath ) )
	.catch( ( error ) => {
		process.stderr.write( String( error && error.message ? error.message : error ) );
		process.exit( 1 );
	} );
`;

/**
 * ホストのユーザーの uid と gid を「uid:gid」の形で返す。
 * wp-env の getHostUser（@wordpress/env の lib/runtime/docker/get-host-user.js）と同じ求め方にそろえる。
 * Windows では uid・gid が -1 になるため、wp-env と同じく 1000 に置き換える。
 *
 * @return uid:gid 形式の文字列
 */
const getHostUidGid = (): string => {
	const { uid, gid } = userInfo();
	return `${ uid === -1 ? 1000 : uid }:${ gid === -1 ? 1000 : gid }`;
};

/**
 * docker compose exec で cli コンテナに入るときの引数を、実行するコマンドの手前まで作る。
 * wp-env run の実処理（@wordpress/env の lib/runtime/docker/index.js の _spawnCommandDirectly）と同じ条件にそろえる。
 * 作業ディレクトリは --env-cwd の既定値「.」を解決した /var/www/html。
 * -T は、wp-env も標準入出力が端末でないときに付けるもの。e2e の呼び出しは stdio が pipe か ignore で端末にならないため、常に付ける。
 *
 * @param composeFile wp-env が作った docker-compose.yml の絶対パス
 * @param hostUidGid  ホストのユーザーの uid:gid
 * @return docker コマンドに渡す引数の配列
 */
const buildComposeExecArgs = (
	composeFile: string,
	hostUidGid: string
): string[] => [
	'compose',
	'-f',
	composeFile,
	'exec',
	'-w',
	'/var/www/html',
	'--user',
	hostUidGid,
	'-T',
	'cli',
];

/**
 * WP-CLI の実行方式を返す。最初の呼び出しで決め、以降はこのプロセスで保持した結果を返す。
 *
 * npx wp-env run は呼ぶたびに wp-env の起動と設定の読み込みが走り、1 回 2 秒前後かかる。
 * e2e は 1 ジョブで数百回呼ぶため、wp-env が内部で実行している docker compose exec を直接呼ぶ。
 * 次のときは npx wp-env run を使う。
 * - 環境変数 VKBM_E2E_WPCLI に wp-env が指定されたとき（速さの比較と切り戻し用）
 * - wp-env の設定から docker-compose.yml を求められない、またはファイルが無いとき
 * - docker compose exec で cli コンテナのコマンドを実行できないとき
 *
 * @return WP-CLI の実行方式
 */
const resolveWpCliRunner = (): WpCliRunner => {
	if ( resolvedWpCliRunner ) {
		return resolvedWpCliRunner;
	}

	// 環境変数で従来の方式が指定されていれば、docker-compose.yml を求めずにそれを使う
	if ( process.env.VKBM_E2E_WPCLI === 'wp-env' ) {
		resolvedWpCliRunner = { kind: 'wp-env' };
		return resolvedWpCliRunner;
	}

	try {
		// wp-env run と同じ作業ディレクトリ・設定ファイルで、wp-env 自身に docker-compose.yml のパスを求めさせる
		const composeFile =
			execFileSync(
				process.execPath,
				[ '-e', RESOLVE_COMPOSE_FILE_SCRIPT, WP_ENV_TESTS_CONFIG ],
				{ encoding: 'utf-8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
			)
				.trim()
				.split( '\n' )
				.pop() ?? '';
		if ( ! existsSync( composeFile ) ) {
			throw new Error(
				`docker-compose.yml not found: "${ composeFile }"`
			);
		}

		// WP-CLI の呼び出しと同じ引数で何もしないコマンドを実行し、cli コンテナに入れることを確かめる
		const hostUidGid = getHostUidGid();
		execFileSync(
			'docker',
			[ ...buildComposeExecArgs( composeFile, hostUidGid ), 'true' ],
			{ stdio: 'pipe' }
		);

		resolvedWpCliRunner = { kind: 'docker', composeFile, hostUidGid };
	} catch ( e ) {
		console.warn(
			`WP-CLI: docker compose exec is unavailable, falling back to "npx wp-env run": ${
				e instanceof Error ? e.message : String( e )
			}`
		);
		resolvedWpCliRunner = { kind: 'wp-env' };
	}
	return resolvedWpCliRunner;
};

/**
 * WP-CLI コマンドを実行するヘルパー（推奨：引数を配列で渡す版）。
 * Helper to run WP-CLI commands via wp-env using execFileSync (recommended).
 *
 * execSync ではなく execFileSync を使用することで、shell 経由のコマンド解釈を
 * 完全にスキップし、コマンドインジェクションの構造的リスクを排除する。
 * Using execFileSync skips shell interpretation entirely, eliminating
 * the structural risk of command injection.
 *
 * 実行方式は resolveWpCliRunner が決める（通常は docker compose exec で cli コンテナに直接入る）。
 * docker compose exec を直接呼ぶ場合、wp-env と違い終了コード 130 も失敗として例外を投げる。
 * 130 は Ctrl-C で抜けた対話コマンドを成功とみなすための扱いで、対話しない e2e では中断を意味するため。
 *
 * @param args WP-CLI に渡す引数の配列（'wp' 以降の各トークン）
 * @param opts execFileSync オプション（encoding は utf-8 で上書き可能）
 * @return コマンドの標準出力（trimmed）
 */
export const wpCliArgs = (
	args: string[],
	opts?: ExecFileSyncOptions
): string => {
	const runner = resolveWpCliRunner();
	const [ file, fileArgs ]: [ string, string[] ] =
		runner.kind === 'docker'
			? [
					'docker',
					[
						...buildComposeExecArgs(
							runner.composeFile,
							runner.hostUidGid
						),
						'wp',
						...args,
					],
			  ]
			: [
					'npx',
					[
						'wp-env',
						'run',
						'--config',
						WP_ENV_TESTS_CONFIG,
						'cli',
						'wp',
						...args,
					],
			  ];
	const out = execFileSync( file, fileArgs, {
		encoding: 'utf-8',
		...opts,
	} );
	// stdio: 'inherit' を指定すると execFileSync は null を返すため、
	// その場合は空文字として扱う（呼び出し側が戻り値を使わないケース用）。
	// execFileSync returns null when stdio is 'inherit'; treat it as
	// an empty string so callers that ignore the return value still work.
	if ( out === null ) {
		return '';
	}
	return out.toString().trim();
};

/**
 * WP-CLI コマンドを実行するヘルパー（後方互換：文字列を空白で分割）。
 * Backwards-compatible helper to run WP-CLI commands from a single string.
 *
 * 既存のスペックファイルは `wpCli('post list --post_type=...')` 形式で
 * 呼んでいるため、引数を空白で分割して wpCliArgs に委譲する。
 * 新規コードでは wpCliArgs を直接使うこと。
 * Existing specs call `wpCli('post list --post_type=...')`; this wrapper
 * splits the string on whitespace and delegates to wpCliArgs.
 * Prefer wpCliArgs for new code.
 *
 * @deprecated 新規コードでは {@link wpCliArgs} を使用してください。
 *
 * このヘルパーは内部で `command.split(/\s+/)` により引数に分解するため、
 * 以下のケースで壊れる/挙動が変わる:
 * - 引数自体に空白を含むケース（例: post タイトル "Hello World"）
 * - シェルの引用符・パイプ・リダイレクトに依存した記法
 *   （execFileSync 化により shell パースを経由しなくなったため）
 *
 * 動的値や空白含み引数を扱う場合は wpCliArgs を、複数文 PHP を渡す場合は
 * {@link wpEvalPhp} を使用してください。
 *
 * This helper splits the input on `\\s+`, so it breaks when an argument
 * itself contains whitespace (e.g. `post_title=Hello World`) or relies on
 * shell-level quoting (which is no longer interpreted after the
 * execFileSync migration). Use {@link wpCliArgs} for dynamic / spaced
 * arguments and {@link wpEvalPhp} for multi-statement PHP.
 *
 * @param      command WP-CLI コマンド文字列（'wp' 以降の部分）
 * @return コマンドの標準出力（trimmed）
 */
export const wpCli = ( command: string ): string =>
	wpCliArgs( command.split( /\s+/ ).filter( Boolean ) );

/**
 * 任意の PHP コードを WP-CLI eval 経由で実行するヘルパー。
 * Helper to run arbitrary PHP code via WP-CLI eval.
 *
 * WP-CLI eval は単一の PHP 式しか受け付けないため、複数文を含む PHP コードは
 * base64 でラップして eval(base64_decode(...)) の形で渡す。
 * shell パース経由のリスクは execFileSync で排除済みなので、base64 ラップは
 * 純粋に WP-CLI 側のパース回避のためのもの。
 * execFileSync removes shell-side parsing risk; the base64 wrap is purely
 * to bypass WP-CLI eval's single-expression constraint.
 *
 * **重要 / IMPORTANT**:
 * base64 エンコードは "shell・WP-CLI のパース" レイヤの脱出を防ぐ目的のもので、
 * **PHP リテラル外への脱出は防げない**。
 * PHP コード本文に動的値を埋め込む場合（例: ``echo ${ id };``）は、その値が
 * `;` や `echo`、引用符などを含む文字列だと PHP 構文として脱出されうる。
 * 動的値を埋め込む際は呼び出し側で **数値化（Number/parseInt）またはホワイトリスト
 * 検証**、文字列の場合は addslashes 相当の処理を必ず行うこと。
 *
 * base64 encoding only escapes the shell / WP-CLI parse layer; it does NOT
 * sandbox values you interpolate inside the PHP literal. Callers are
 * responsible for numeric coercion / allowlist validation of any dynamic
 * value embedded into the PHP code.
 *
 * @param phpCode 実行する PHP コード（複数文可、末尾セミコロン推奨）
 * @param opts    execFileSync オプション
 * @return コマンドの標準出力（trimmed）
 */
export const wpEvalPhp = (
	phpCode: string,
	opts?: ExecFileSyncOptions
): string => {
	const base64 = Buffer.from( phpCode ).toString( 'base64' );
	return wpCliArgs( [ 'eval', `eval(base64_decode("${ base64 }"));` ], opts );
};

/**
 * WP管理画面にログインする共通ヘルパー。
 * Common helper to log in to the WP admin dashboard.
 *
 * @param page     Playwright の Page オブジェクト
 * @param user     ユーザー名（デフォルト: admin）
 * @param password パスワード（デフォルト: password）
 */
export const loginAsAdmin = async (
	page: Page,
	user: string = 'admin',
	password: string = 'password'
) => {
	// まずダッシュボードにアクセスして、既にログイン済みか確認
	// First check if already logged in by accessing wp-admin
	// 待つのは DOM の構築まで。ダッシュボードは画像・外部リソース・Heartbeat を含み、
	// load イベントまで待つと重い環境で時間切れになりやすい（ログイン済みかの判定には不要）。
	await page.goto( '/wp-admin/', { waitUntil: 'domcontentloaded' } );

	// ログインフォームが表示された場合のみログイン処理を行う
	// Only perform login if the login form is displayed
	if ( page.url().includes( 'wp-login.php' ) ) {
		// ログイン画面は load 後のスクリプト（wp-login.js）が入力欄を空にしてフォーカスし直すため、
		// load を待ってから入力する（待たないと入力した値が消える・欄を取り違える）。
		await page.waitForLoadState( 'load' );
		// さらに wp-login.js は load の少し後（setTimeout）にユーザー名欄へフォーカスして全選択する。
		// 先にパスワード欄へ入力するとその最中にフォーカスを奪われ、入力がユーザー名欄に入るため、
		// ユーザー名欄にフォーカスが移るのを待ってから入力する。
		await expect( page.locator( '#user_login' ) )
			.toBeFocused( { timeout: 5000 } )
			.catch( () => {
				// フォーカス処理が無い画面では待たずに進む。
			} );
		await page.locator( '#user_login' ).fill( user );
		await page.locator( '#user_pass' ).fill( password );
		// 入力が取り違えられていないことを確かめてから送信する。
		await expect( page.locator( '#user_login' ) ).toHaveValue( user );
		await expect( page.locator( '#user_pass' ) ).toHaveValue( password );
		await page.locator( '#wp-submit' ).click();
		// ログイン画面の URL にも redirect_to=…/wp-admin/ が含まれるため、/wp-admin/ の一致では
		// 送信前に待ちが終わってしまう。ログイン画面から離れたことで待つ。
		await page.waitForURL(
			( url ) => ! url.pathname.includes( 'wp-login.php' ),
			{
				// ログイン後の画面（ダッシュボード等）の load までは待たない。
				// 離れた時点でログイン Cookie は設定済みで、後続の goto は Cookie を使える。
				waitUntil: 'domcontentloaded',
				timeout: 30000,
			}
		);
	}
};

/**
 * 管理者のブロックエディター設定を、e2e の前提の状態にそろえるヘルパー。
 *
 * 「ようこそ」案内とパターン選択の案内を出さず、メタボックス欄を開いた状態にする。
 * 案内やメタボックス欄の折りたたみが、編集画面の欄の操作を妨げるため。
 * global-setup.ts（全 spec の開始時）と、編集画面を開く spec の両方から呼ぶ。
 *
 * 管理者がいない、または書き込んだ値を読み戻せないときは例外を投げる。
 */
export const setAdminBlockEditorPreferences = (): void => {
	// 管理者が無ければ書き込まずに止め、書き込めたかは読み戻して確かめる。
	// 成功時だけ固有の目印を出し、出力との完全一致で判定する（警告などの混入を成功と誤認しないため）。
	const result = wpEvalPhp( `
		global $wpdb;
		$user = get_user_by( 'login', 'admin' );
		if ( ! $user ) {
			echo 'NO_ADMIN';
			return;
		}
		$key   = $wpdb->get_blog_prefix() . 'persisted_preferences';
		$prefs = array(
			'core/edit-post' => array(
				'welcomeGuide'        => false,
				'metaBoxesMainIsOpen' => true,
			),
			'core'           => array(
				'enableChoosePatternModal' => false,
			),
		);
		update_user_meta( $user->ID, $key, $prefs );
		echo get_user_meta( $user->ID, $key, true ) === $prefs ? 'VKBM_PREFS_OK' : 'VKBM_PREFS_NOT_SAVED';
	` ).trim();
	if ( result !== 'VKBM_PREFS_OK' ) {
		throw new Error(
			`Failed to set block editor preferences for admin: "${ result }"`
		);
	}
};

/**
 * スタッフ（リソース）の post ID を取得するヘルパー。
 * global-setup が作成した「Staff 1」をタイトルで特定する。
 *
 * 戻り値は `/^\d+$/` で数値検証済みの文字列のみ返す。これにより
 * 呼び出し側で wpEvalPhp に埋め込んでも PHP リテラル外への脱出を防げる。
 * The return value is validated against `/^\d+$/` so it is safe to
 * interpolate into PHP code via wpEvalPhp (no literal-escape risk).
 *
 * @return 共通スタッフ「Staff 1」の post ID（数値文字列のみ）
 */
export const getStaffId = (): string => {
	const result = wpEvalPhp( `
		$ids = get_posts( array(
			'post_type' => 'vkbm_resource', 'post_status' => 'publish',
			'title' => 'Staff 1', 'numberposts' => 1, 'fields' => 'ids',
			'orderby' => 'ID', 'order' => 'ASC',
		) );
		echo $ids ? (int) $ids[0] : '';
	` ).trim();
	// 空文字または非数値は不正値として扱う（wpEvalPhp 埋め込みを堅牢化）
	// Reject empty or non-numeric IDs to harden downstream wpEvalPhp interpolation
	if ( ! result || ! /^\d+$/.test( result ) ) {
		throw new Error(
			`Staff "Staff 1" not found, or invalid ID returned: "${ result }". Ensure global setup has run.`
		);
	}
	return result;
};

/**
 * global-setup.ts が作成する基本のサービスメニューのタイトル。
 * Title of the baseline service menu created by global-setup.ts.
 */
export const GLOBAL_SETUP_SERVICE_MENU_TITLE = 'Service Menu 1';

/**
 * サービスメニューの post ID を取得するヘルパー。
 * Helper to get the post ID of the service menu created by global-setup.
 *
 * 「いちばん新しい公開メニュー」ではなく、global-setup.ts が作る
 * 「Service Menu 1」をタイトルで探して返す。他の spec が作ったテスト用メニュー
 * （担当スタッフ無し等）が後始末されずに残っても、別メニューを掴んで予約系テストが
 * 連鎖失敗しないようにするため（#566）。global-setup は開始時に既存メニューを
 * 全削除してから作り直すため、タイトル一致は通常1件。複数あれば最古（ID 最小）を返す。
 * Looks the menu up by title instead of "newest published", so leftover menus from
 * other specs cannot be picked up by mistake (#566).
 *
 * 戻り値は `/^\d+$/` で数値検証済みの文字列のみ返す。これにより
 * 呼び出し側で wpEvalPhp に埋め込んでも PHP リテラル外への脱出を防げる。
 * The return value is validated against `/^\d+$/` so it is safe to
 * interpolate into PHP code via wpEvalPhp (no literal-escape risk).
 *
 * @return 「Service Menu 1」の post ID（数値文字列のみ）
 */
export const getServiceMenuId = (): string => {
	const result = wpEvalPhp(
		`
		$ids = get_posts( array(
			'post_type'      => 'vkbm_service_menu',
			'post_status'    => 'publish',
			'title'          => '${ GLOBAL_SETUP_SERVICE_MENU_TITLE }',
			'posts_per_page' => 1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		) );
		echo $ids ? (int) $ids[0] : '';
	`
	).trim();
	// 空文字または非数値は不正値として扱う（wpEvalPhp 埋め込みを堅牢化）
	// Reject empty or non-numeric IDs to harden downstream wpEvalPhp interpolation
	if ( ! result || ! /^\d+$/.test( result ) ) {
		throw new Error(
			`Service menu "${ GLOBAL_SETUP_SERVICE_MENU_TITLE }" not found, or invalid ID returned: "${ result }". Ensure global setup has run.`
		);
	}
	return result;
};

/**
 * Asia/Tokyo タイムゾーンの年・月・日を formatToParts() で取得するヘルパー。
 * locale 文字列のフォーマットに依存せず、安定して YYYY/MM/DD を返す。
 * Helper to get year/month/day parts in Asia/Tokyo timezone using formatToParts().
 *
 * @param date Date オブジェクト
 * @return year, month, day の各文字列（ゼロパディング済み）
 */
export const getTokyoDateParts = (
	date: Date
): { year: string; month: string; day: string } => {
	const parts = new Intl.DateTimeFormat( 'en', {
		timeZone: 'Asia/Tokyo',
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
	} ).formatToParts( date );

	return {
		year: parts.find( ( part ) => part.type === 'year' )?.value ?? '',
		month: parts.find( ( part ) => part.type === 'month' )?.value ?? '',
		day: parts.find( ( part ) => part.type === 'day' )?.value ?? '',
	};
};

/**
 * Asia/Tokyo タイムゾーンの YYYY-MM-DD 形式で日付文字列を返すヘルパー。
 * Helper to format a Date as YYYY-MM-DD in Asia/Tokyo timezone.
 *
 * @param date Date オブジェクト
 * @return YYYY-MM-DD 形式の文字列（Asia/Tokyo）
 */
export const formatDateTokyo = ( date: Date ): string => {
	const { year, month, day } = getTokyoDateParts( date );
	return `${ year }-${ month }-${ day }`;
};

/**
 * Asia/Tokyo 基準の「当月」と「翌月」の year/month を返すヘルパー。
 * 12月の場合は翌月を翌年1月に繰り上げる（年跨ぎ）。
 * シフト seeding（global-setup.ts / proof spec の復元）で当月＋翌月を投入する際、
 * 年跨ぎロジックの重複を避けるために共通化したもの。
 * Helper that returns the current and next month (year/month) in Asia/Tokyo,
 * rolling December over to January of the next year. Centralizes the
 * year-rollover logic shared by shift seeding (global-setup.ts and the
 * proof spec restore).
 *
 * @return 当月・翌月の { year, month } を順に並べた配列（month は 1-12）
 */
export const getCurrentAndNextTokyoMonths = (): Array< {
	year: number;
	month: number;
} > => {
	// 現在時刻を Asia/Tokyo 基準の年・月に変換する。
	// Convert "now" to the year/month in Asia/Tokyo.
	const tokyoNow = getTokyoDateParts( new Date() );
	const currentYear = Number.parseInt( tokyoNow.year, 10 );
	const currentMonth = Number.parseInt( tokyoNow.month, 10 );
	// 翌月（12月の場合は翌年1月へ繰り上げる）。
	// Next month, rolling December over to January of the following year.
	const nextMonth = currentMonth === 12 ? 1 : currentMonth + 1;
	const nextMonthYear = currentMonth === 12 ? currentYear + 1 : currentYear;

	return [
		{ year: currentYear, month: currentMonth },
		{ year: nextMonthYear, month: nextMonth },
	];
};

/**
 * 指定月のシフトを作成するヘルパー。
 * 既存のシフトがあれば更新、なければ新規作成する。
 * Helper to create or update a shift for a given month.
 *
 * 引数は PHP コードに埋め込まれるため、呼び出し時に必ず数値として検証する:
 * - staffId は数字のみで構成された文字列であること
 * - year は整数であること
 * - month は 1〜12 の整数であること
 *
 * Inputs are interpolated into PHP, so each value is validated as a number:
 * - staffId must be a numeric string
 * - year must be an integer
 * - month must be an integer in 1..12
 *
 * @param staffId スタッフの post ID（数値文字列）
 * @param year    シフト年（整数）
 * @param month   シフト月（1-12 の整数）
 */
export const createShiftForMonth = (
	staffId: string,
	year: number,
	month: number
) => {
	// staffId の数値検証（非数値文字列だと PHP リテラル外への脱出リスク）
	// Validate staffId is numeric to prevent PHP literal escape
	if ( ! /^\d+$/.test( staffId ) ) {
		throw new Error( `Invalid staffId: "${ staffId }"` );
	}
	// year / month の整数検証（month=13 等の不正値で他月を静かに作らないように）
	// Validate year/month so month=13 etc. cannot silently create a shift for the wrong month
	if (
		! Number.isInteger( year ) ||
		! Number.isInteger( month ) ||
		month < 1 ||
		month > 12
	) {
		throw new Error(
			`Invalid shift target: year=${ year }, month=${ month }`
		);
	}
	// 検証済み staffId をさらに数値化して PHP に渡す（多重の保険）
	// Coerce the validated staffId to a JS number for an additional safety layer
	const safeStaffId = Number.parseInt( staffId, 10 );

	// PHP コードで既存シフトのチェック → 更新 or 新規作成を一括実行
	// Execute PHP code to check for existing shift and update or create
	const createShiftCode = `
		$resource_id = ${ safeStaffId };
		$year = ${ year };
		$month = ${ month };
		$days_in_month = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
		$days = [];
		for ($d = 1; $d <= $days_in_month; $d++) {
			$days[$d] = [
				'status' => 'open',
				'slots' => [['start' => '09:00', 'end' => '18:00']]
			];
		}
		$existing = get_posts([
			'post_type' => 'vkbm_shift',
			'post_status' => 'any',
			'meta_query' => [
				['key' => '_vkbm_shift_resource_id', 'value' => $resource_id],
				['key' => '_vkbm_shift_year', 'value' => $year],
				['key' => '_vkbm_shift_month', 'value' => $month],
			],
			'fields' => 'ids',
		]);
		if (!empty($existing)) {
			$post_id = $existing[0];
			update_post_meta($post_id, '_vkbm_shift_days', $days);
		} else {
			$post_id = wp_insert_post([
				'post_type'   => 'vkbm_shift',
				'post_status' => 'publish',
				'post_title'  => sprintf('%d-%02d Staff %d', $year, $month, $resource_id),
			]);
			// wp_insert_post は失敗時に 0 または WP_Error を返す。失敗を呼び出し側で
			// fail-fast 判定できるよう "Error: ..." を echo して以降の処理を打ち切る。
			if (is_wp_error($post_id) || !$post_id) {
				echo 'Error: ' . (is_wp_error($post_id) ? $post_id->get_error_message() : 'wp_insert_post returned 0');
				return;
			}
			update_post_meta($post_id, '_vkbm_shift_resource_id', $resource_id);
			update_post_meta($post_id, '_vkbm_shift_year', $year);
			update_post_meta($post_id, '_vkbm_shift_month', $month);
			update_post_meta($post_id, '_vkbm_shift_days', $days);
		}
		echo $post_id;
	`;
	// wpEvalPhp 経由で base64 ラップ＋execFileSync 実行に統一
	// Use wpEvalPhp to consolidate base64 wrapping + execFileSync execution
	//
	// 戻り値（echo された post ID）を検証し、数値の正の整数でなければ throw して
	// fail-fast する。旧インライン seeding が持っていた失敗検知を helper 集約後も維持し、
	// global-setup の当月+翌月 seeding 等が最初の失敗で明確に止まるようにする。
	// Validate the echoed post ID and throw on failure to preserve the fail-fast
	// behavior the old inline seeding had before this was centralized.
	const result = wpEvalPhp( createShiftCode ).trim();
	if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
		throw new Error(
			`Shift seeding failed for ${ year }-${ month } (Staff ${ safeStaffId }): ${
				result || '(empty output)'
			}`
		);
	}
};

/**
 * プロバイダー設定で staff_enabled を切り替えるヘルパー。
 * Helper to toggle the staff_enabled provider setting.
 *
 * @param enabled true で有効、false で無効
 */
export const setStaffEnabled = ( enabled: boolean ): void => {
	const val = enabled ? '1' : '0';
	// PHP の !empty() に合わせて 1 または 0 をセットする
	// Set 1 or 0 to match PHP's !empty() check
	const phpCode = `
		$s = get_option( 'vkbm_provider_settings', array() );
		$s['staff_enabled'] = ${ val };
		update_option( 'vkbm_provider_settings', $s );
	`;
	// wpEvalPhp 経由で base64 ラップ＋execFileSync 実行に統一
	// Use wpEvalPhp to consolidate base64 wrapping + execFileSync execution
	wpEvalPhp( phpCode );
};

/**
 * プロバイダー設定の現在の staff_enabled 値を取得するヘルパー。
 *
 * テストで元の状態を保存し、後片付けで正確に復元するために使用する。
 *
 * @return true で有効、false で無効
 */
export const getStaffEnabled = (): boolean => {
	const phpCode = `
		$s = get_option( 'vkbm_provider_settings', array() );
		echo empty( $s['staff_enabled'] ) ? '0' : '1';
	`;
	return wpEvalPhp( phpCode ).trim() === '1';
};

/**
 * プロバイダー設定で「予約ページの表示要素」の「サービスメニュー一覧」
 * （reservation_show_menu_list）を切り替えるヘルパー（issue #435）。
 *
 * @param enabled true で有効、false で無効
 */
export const setMenuListDisplayEnabled = ( enabled: boolean ): void => {
	const val = enabled ? 'true' : 'false';
	wpEvalPhp(
		`
			$s = get_option( 'vkbm_provider_settings', array() );
			$s['reservation_show_menu_list'] = ${ val };
			update_option( 'vkbm_provider_settings', $s );
		`
	);
};

/**
 * プロバイダー設定の現在の reservation_show_menu_list 値を取得するヘルパー。
 *
 * テストで元の状態を保存し、後片付けで正確に復元するために使用する。
 *
 * 保存済みオプションを直接 empty() 判定すると、キー未保存時（既定値 true）を
 * false と誤判定する（アプリ側は Settings_Repository::get_settings() で
 * 既定値を補ってから判定している）。同じ既定値解決を経由させるため、
 * アプリと同じ Settings_Repository::get_settings() 経由で判定する。
 *
 * @return true で有効、false で無効
 */
export const getMenuListDisplayEnabled = (): boolean => {
	const phpCode = `
		$repository = new \\VKBookingManager\\ProviderSettings\\Settings_Repository();
		$s = $repository->get_settings();
		echo empty( $s['reservation_show_menu_list'] ) ? '0' : '1';
	`;
	return wpEvalPhp( phpCode ).trim() === '1';
};

/**
 * プロバイダー設定で「予約ページの表示要素」の「絞り込み検索」
 * （reservation_show_menu_search）を切り替えるヘルパー（issue #435）。
 *
 * @param enabled true で有効、false で無効
 */
export const setMenuSearchDisplayEnabled = ( enabled: boolean ): void => {
	const val = enabled ? 'true' : 'false';
	wpEvalPhp(
		`
			$s = get_option( 'vkbm_provider_settings', array() );
			$s['reservation_show_menu_search'] = ${ val };
			update_option( 'vkbm_provider_settings', $s );
		`
	);
};

/**
 * プロバイダー設定の現在の reservation_show_menu_search 値を取得するヘルパー。
 *
 * テストで元の状態を保存し、後片付けで正確に復元するために使用する。
 *
 * getMenuListDisplayEnabled と同様、既定値解決を Settings_Repository に揃える
 * （reservation_show_menu_search の既定値は false のため実害は無いが、取得方法を統一する）。
 *
 * @return true で有効、false で無効
 */
export const getMenuSearchDisplayEnabled = (): boolean => {
	const phpCode = `
		$repository = new \\VKBookingManager\\ProviderSettings\\Settings_Repository();
		$s = $repository->get_settings();
		echo empty( $s['reservation_show_menu_search'] ) ? '0' : '1';
	`;
	return wpEvalPhp( phpCode ).trim() === '1';
};

/**
 * このプラグインの実在スラッグ（= マウント元フォルダ名）を解決する。
 * Resolve this plugin's actual slug (= the wp-env mounted directory name).
 *
 * wp-env はカレントディレクトリ（`.`）をフォルダ名そのままのスラッグでマウントするため、
 * CI（vk-booking-manager-pro）と git worktree（agent-xxxx 等）でスラッグが食い違う。
 * プラグイン本体ファイル名は `vk-booking-manager.php` で固定なので、
 * インストール済みプラグインの中から `<slug>/vk-booking-manager.php` を持つものを探す。
 *
 * wp-env mounts the current directory using its folder name as the slug, so the
 * slug differs between CI (vk-booking-manager-pro) and git worktrees (agent-xxxx).
 * The plugin's main file name is always `vk-booking-manager.php`, so we look up
 * the installed plugin whose file is `<slug>/vk-booking-manager.php`.
 *
 * @return 解決したプラグインスラッグ
 */
export const resolvePluginSlug = (): string => {
	// plugin list を JSON で取得し JSON.parse でパースする（CSV を手動分割すると
	// フォルダ名に `,` を含む場合に誤判定しうるため）。file フィールドは
	// `<slug>/<main-file>.php` 形式。
	// Parse `plugin list` as JSON instead of hand-splitting CSV (which would
	// misparse folder names containing `,`). The `file` field is
	// `<slug>/<main-file>.php`.
	const plugins = JSON.parse(
		wpCliArgs(
			[ 'plugin', 'list', '--fields=name,file', '--format=json' ],
			{ stdio: 'pipe' }
		)
	) as Array< { name: string; file: string } >;

	for ( const { name, file } of plugins ) {
		// file が `<slug>/vk-booking-manager.php` と厳密一致すれば当該プラグイン。
		// If `file` exactly matches `<slug>/vk-booking-manager.php`, this is the plugin.
		if ( file === `${ name }/vk-booking-manager.php` ) {
			return name;
		}
	}

	// 見つからない場合は従来の固定スラッグにフォールバック（CI の通常ケース）。
	// Fall back to the conventional hardcoded slug (covers normal CI checkout).
	return 'vk-booking-manager-pro';
};

/**
 * HTML 文字列から、指定 id を持つ最初の要素の開始タグを抜き出す（簡易パーサ）。
 * hidden 属性の有無を確認する用途に限定する。
 *
 * Extracts the opening tag of the first element with the given id from an HTML
 * string (a minimal parser scoped to checking for the `hidden` attribute).
 *
 * #412 A-1/A-4/B-4 以降、指名可否や複数人一括予約の可否で出し分けるフィールド群は
 * 「常に DOM に描画し、hidden 属性のみで表示/非表示を切り替える」方式になったため、
 * 各 spec で「フィールドが DOM に無いこと」ではなく「hidden 属性が付いていること」を
 * 検証する必要がある。この用途で複数の spec ファイルから共有して使う。
 *
 * Since #412 A-1/A-4/B-4, fields that toggle based on nomination or multi-guest
 * settings are always rendered in the DOM and only the `hidden` attribute
 * controls visibility. Specs must therefore assert on the `hidden` attribute
 * rather than on the field's absence from the DOM. Shared across multiple spec
 * files for this purpose.
 *
 * @param html HTML 文字列。 / HTML string.
 * @param id   対象要素の id 属性値。 / The target element's id attribute value.
 * @return 開始タグの文字列（`<tr id="...">` 等）。見つからなければ空文字。
 *         The opening tag string (e.g. `<tr id="...">`). Empty string if not found.
 */
export const extractOpeningTagById = ( html: string, id: string ): string => {
	const match = html.match(
		new RegExp( `<[a-zA-Z]+[^>]*\\bid="${ id }"[^>]*>` )
	);
	return match ? match[ 0 ] : '';
};

/**
 * id 属性を持つ要素の中身（開始タグと終了タグの間のテキスト）を取り出すヘルパー。
 *
 * 見出し・説明文などの周辺にも同じ語（別条件用のラベル名など）が出てくる要素は、
 * HTML 全体に対する含む/含まないの判定では周辺の文言まで拾ってしまい、対象要素
 * 自体の中身とは無関係に結果がぶれる。対象要素の中身だけに絞って判定するために使う。
 * ネストした同名タグが無い単純な要素（label・span 等の見出し要素）を対象にした
 * 実装で、入れ子構造までは解決しない。
 *
 * Extracts the text content of an element identified by its id attribute
 * (the text between its opening and closing tags). Useful when other text
 * near the element (e.g. a label used under a different condition) contains
 * the same words, so asserting against the whole HTML would be unreliable.
 * Intended for simple, non-nested elements (labels, spans, etc.).
 *
 * @param html HTML 文字列。 / HTML string.
 * @param id   対象要素の id 属性値。 / The target element's id attribute value.
 * @return 要素の中身の文字列（前後の空白はトリム）。見つからなければ空文字。
 *         The element's text content (surrounding whitespace trimmed). Empty string if not found.
 */
export const extractElementTextById = ( html: string, id: string ): string => {
	const openingTag = extractOpeningTagById( html, id );
	if ( ! openingTag ) {
		return '';
	}

	const tagNameMatch = openingTag.match( /^<([a-zA-Z]+)/ );
	if ( ! tagNameMatch ) {
		return '';
	}

	const startIndex = html.indexOf( openingTag ) + openingTag.length;
	const closeTag = `</${ tagNameMatch[ 1 ] }>`;
	const endIndex = html.indexOf( closeTag, startIndex );
	if ( endIndex === -1 ) {
		return '';
	}

	return html.slice( startIndex, endIndex ).trim();
};

/**
 * ブロックエディタの上部に出る「警告」の通知（core/notices の warning）を指すセレクタ。
 *
 * WordPress 7.2 で通知の部品が変わり、通知の要素のクラスが `.components-notice` から
 * `.notices-inline-notices__notice` になった。どちらの版にもある通知の一覧（`.editor-notices__dismissible`）と、
 * どちらの版でも通知の要素に付く種類のクラス（`.is-warning`）で指す。
 */
export const EDITOR_WARNING_NOTICE_SELECTOR =
	'.editor-notices__dismissible .is-warning';

/**
 * ブロックエディタの保存ボタンを押し、指定した文言を含むサービスメニューのお知らせが画面へ返るまで待つ。
 *
 * お知らせが出るまでには「投稿の保存」「メタボックスの送信」「お知らせの取得」の 3 回の通信があり、
 * 高負荷時は合計で数十秒かかる。クリックからの固定の時間枠で画面を待つと時間切れになるため、
 * お知らせの応答そのものを待つ（上限はテスト全体の制限時間）。
 * この応答が返った時点で、メタボックスの保存は終わっている。
 *
 * @param page     Playwright の Page。
 * @param expected お知らせに含まれる文言。
 */
export const saveAndWaitForServiceMenuNotice = async (
	page: Page,
	expected: string
): Promise< void > => {
	const noticeResponse = page.waitForResponse(
		async ( response ) => {
			if ( ! response.url().includes( 'service-menu-notice' ) ) {
				return false;
			}
			const body = await response.json().catch( () => null );
			return !! body?.message?.includes( expected );
		},
		{ timeout: 0 }
	);
	await page.locator( '.editor-post-publish-button' ).click();
	await noticeResponse;
};
