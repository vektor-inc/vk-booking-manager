#!/usr/bin/env node

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawnSync } = require( 'child_process' );

// 古いWP-CLIは未翻訳の空文字も出力し、WordPressの原文へのフォールバックを消す。
// 生成前に翻訳済みの項目だけに絞り、WP-CLIの版による違いを防ぐ。
const temporary = fs.mkdtempSync( path.join( os.tmpdir(), 'vkbm-i18n-' ) );
let status = 1;
try {
	const source = path.join( temporary, 'vk-booking-manager-ja.po' );
	const filtered = spawnSync(
		'msgattrib',
		[
			'--translated',
			'--no-fuzzy',
			'languages/vk-booking-manager-ja.po',
			'-o',
			source,
		],
		{ stdio: 'inherit' }
	);
	if ( filtered.status === 0 ) {
		const generated = spawnSync(
			'wp',
			[ 'i18n', 'make-php', source, 'languages' ],
			{ stdio: 'inherit' }
		);
		status = generated.status ?? 1;
	}
} finally {
	fs.rmSync( temporary, { recursive: true, force: true } );
}
process.exit( status );
