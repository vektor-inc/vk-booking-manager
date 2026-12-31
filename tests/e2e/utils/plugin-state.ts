/**
 * テストの間だけプラグインを有効にして、終わったら元に戻すためのヘルパー。
 *
 * WP-CLI の実行は引数で受け取るため、単体テスト（Jest）でも確かめられる。
 */

/** WP-CLI を実行して標準出力を返す関数。失敗した場合は例外を投げる。 */
type RunWpCli = ( args: string[] ) => string;

/** このテストが実際に行った変更。 */
export type PluginChanges = { installed: boolean; activated: boolean };

/**
 * プラグインを有効にする（未インストールなら wordpress.org から入れる）。
 *
 * 状態は成功した `wp plugin list` の出力から決める。取得に失敗した場合は、
 * 何も変更せずに例外をそのまま伝える（失敗を「未インストール」と取り違えると、
 * 元からあったプラグインを後始末で削除してしまうため）。
 *
 * @param slug     プラグインのスラッグ。
 * @param runWpCli WP-CLI を実行する関数。
 * @param changes  成功した変更を書き込むオブジェクト。途中で失敗しても、そこまでの分が残る。
 */
export const ensurePluginActive = (
	slug: string,
	runWpCli: RunWpCli,
	changes: PluginChanges
): void => {
	const plugins: { name: string; status: string }[] = JSON.parse(
		runWpCli( [
			'plugin',
			'list',
			'--format=json',
			'--fields=name,status',
		] )
	);
	const current = plugins.find( ( plugin ) => plugin.name === slug );

	if ( ! current ) {
		runWpCli( [ 'plugin', 'install', slug ] );
		changes.installed = true;
	}
	if ( ! current || current.status === 'inactive' ) {
		runWpCli( [ 'plugin', 'activate', slug ] );
		changes.activated = true;
	}
};

/**
 * ensurePluginActive() が行った変更だけを戻す。
 *
 * @param slug     プラグインのスラッグ。
 * @param runWpCli WP-CLI を実行する関数。
 * @param changes  ensurePluginActive() が書き込んだ変更。
 */
export const restorePlugin = (
	slug: string,
	runWpCli: RunWpCli,
	changes: PluginChanges
): void => {
	if ( changes.installed ) {
		// このテストで入れた場合は、データごと削除する。
		runWpCli( [ 'plugin', 'uninstall', slug, '--deactivate' ] );
	} else if ( changes.activated ) {
		runWpCli( [ 'plugin', 'deactivate', slug ] );
	}
};

/**
 * 後始末をすべて実行し、失敗があれば最後にまとめて例外にする。
 *
 * @param tasks 後始末の処理。
 */
export const runAllCleanups = ( tasks: ( () => void )[] ): void => {
	const failures: string[] = [];
	for ( const task of tasks ) {
		try {
			task();
		} catch ( error ) {
			failures.push(
				error instanceof Error ? error.message : String( error )
			);
		}
	}
	if ( failures.length ) {
		throw new Error(
			`後始末に失敗しました（${ failures.length } 件）:\n${ failures.join(
				'\n'
			) }`
		);
	}
};
