#!/usr/bin/env node
/**
 * AI 連携の同梱に不要な、依存ライブラリの単体プラグイン用起動ファイルを配布物から除く。
 * Core は Composer のクラスから MCP Adapter を起動するため、このファイルは使わない。
 */
const fs = require( 'fs' );
const path = require( 'path' );

// 作業中の vendor を変更せず、Pro 版の配布物だけを対象にする。
const distRoot = path.resolve( __dirname, '../dist/vk-booking-manager-pro' );
fs.rmSync(
	path.join( distRoot, 'vendor/wordpress/mcp-adapter/mcp-adapter.php' ),
	{
		force: true,
	}
);
