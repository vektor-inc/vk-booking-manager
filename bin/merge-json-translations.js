#!/usr/bin/env node

/**
 * Merge translations from bundled component files into main translation files.
 *
 * This script handles four scenarios:
 * 1. booking-ui files (daily-slot-list.js, calendar-grid.js, etc.) are bundled into app.js
 * 2. menu-loop/edit.js is bundled into menu-loop/index.js
 * 3. menu-card/edit.js is bundled into menu-card/index.js
 * 4. reservation-button/edit.js is bundled into reservation-button/index.js
 *
 * Since wp i18n make-json generates separate JSON files for each source file,
 * but these components are bundled together, their translations need to be merged.
 */

const fs = require( 'fs' );
const path = require( 'path' );

const languagesDir = path.join( __dirname, '..', 'languages' );
const locale = 'ja';
const domain = 'vk-booking-manager';

// Find all JSON files
const jsonFiles = fs
	.readdirSync( languagesDir )
	.filter(
		( file ) =>
			file.endsWith( '.json' ) &&
			file.startsWith( `${ domain }-${ locale }-` )
	)
	.map( ( file ) => ( {
		filename: file,
		path: path.join( languagesDir, file ),
	} ) );

let totalMergedCount = 0;

// ============================================
// Part 1: Merge booking-ui files into app.js
// ============================================
const bookingUiDir = path.join(
	__dirname,
	'..',
	'src',
	'blocks',
	'reservation',
	'booking-ui'
);
const reservationComponentsDir = path.join(
	__dirname,
	'..',
	'src',
	'blocks',
	'reservation',
	'components'
);
if (
	fs.existsSync( bookingUiDir ) ||
	fs.existsSync( reservationComponentsDir )
) {
	// 自動的に booking-ui ディレクトリ内の全ての .js ファイルを検出（index.js は除外）
	const bookingUiFiles = fs.existsSync( bookingUiDir )
		? fs
				.readdirSync( bookingUiDir )
				.filter(
					( file ) => file.endsWith( '.js' ) && file !== 'index.js'
				)
				.map(
					( file ) => `src/blocks/reservation/booking-ui/${ file }`
				)
		: [];

	// 自動的に components ディレクトリ内の全ての .js ファイルを検出（index.js は除外）
	const reservationComponentFiles = fs.existsSync( reservationComponentsDir )
		? fs
				.readdirSync( reservationComponentsDir )
				.filter(
					( file ) => file.endsWith( '.js' ) && file !== 'index.js'
				)
				.map(
					( file ) => `src/blocks/reservation/components/${ file }`
				)
		: [];

	// 宿泊用の画面（lodging/）は別チャンクに分かれるが、翻訳は app.js の JSON にまとめて読み込まれる
	// （チャンクは WordPress に登録されたスクリプトではなく、専用の翻訳 JSON を持てないため）。
	const lodgingDir = path.join(
		__dirname,
		'..',
		'src',
		'blocks',
		'reservation',
		'lodging'
	);
	const lodgingFiles = fs.existsSync( lodgingDir )
		? fs
				.readdirSync( lodgingDir )
				.filter( ( file ) => file.endsWith( '.js' ) )
				.map( ( file ) => `src/blocks/reservation/lodging/${ file }` )
		: [];

	// app.js にバンドルされる reservation 配下の追加コンポーネントもマージ対象に含める。
	// WordPress 側では build/blocks/reservation/view.js のハッシュで翻訳JSONを探すが、
	// 本プラグインでは filter_script_translation_file() で app.js の JSON を返す設計のため、
	// app.js にバンドルされる全ての翻訳を app.js の JSON に集約しておく必要がある。
	const reservationBundledFiles = [
		'src/blocks/reservation/view-visibility.js',
		'src/blocks/reservation/booking-confirm-app.js',
		// 予約料金の「Free」表示（app.js にバンドルされる）。
		'src/blocks/shared/pricing.js',
		// invalid_json エラー文言（resolveApiErrorMessage）。app.js / booking-confirm-app.js の
		// 両方から import され app.js にバンドルされるため、他の shared/ 配下ファイルと違い
		// ここに含める必要がある（安藤レビュー指摘 HIGH-1）。
		'src/blocks/shared/rest-error-message.js',
		// #503: 料金欄の「サービス基本料金（単価 × 人数）」の見出し。app.js / booking-confirm-app.js の
		// 両方から import され app.js にバンドルされるため、ここに含める。
		'src/blocks/reservation/pricing-breakdown.js',
		// 予約作成 API の失敗を扱うヘルパー（booking-confirm-app.js から import され app.js にバンドルされる）。
		'src/blocks/reservation/booking-confirm-error.js',
		// リソースタグ絞り込み0件時の文言を扱うヘルパー（app.js から import され同じバンドルに入る）。
		'src/blocks/reservation/resource-tag-empty-message.js',
		// ゲスト予約のお客様情報の入力チェック文言（app.js から import され同じバンドルに入る）。
		// reservation/ 直下のファイルは自動で拾われないため、ここに含めないと英語のまま表示される。
		'src/blocks/reservation/guest-booking.js',
		// ゲスト予約の確認リンクを開いた後の結果画面の文言（app.js から import され同じバンドルに入る）。
		// 上と同じ理由で、ここに含める必要がある。
		'src/blocks/reservation/guest-verify-result-screen.js',
	];

	const sourcesToMerge = [
		...bookingUiFiles,
		...reservationComponentFiles,
		...lodgingFiles,
		...reservationBundledFiles,
	];

	console.log(
		`\n[Reservation Block] Found ${ sourcesToMerge.length } bundled files to merge into app.js:`,
		sourcesToMerge.join( ', ' )
	);

	// Find app.js translation file
	let appJsFile = null;
	for ( const file of jsonFiles ) {
		const content = fs.readFileSync( file.path, 'utf8' );
		const data = JSON.parse( content );
		if (
			data.source &&
			data.source.includes( 'src/blocks/reservation/app.js' )
		) {
			appJsFile = { ...file, data };
			break;
		}
	}

	if ( appJsFile ) {
		// Find bundled translation files and merge them
		let mergedCount = 0;
		const appMessages = appJsFile.data.locale_data.messages || {};

		for ( const source of sourcesToMerge ) {
			const bookingUiFile = jsonFiles.find( ( file ) => {
				const content = fs.readFileSync( file.path, 'utf8' );
				const data = JSON.parse( content );
				return data.source && data.source.includes( source );
			} );

			if ( bookingUiFile ) {
				const bookingUiData = JSON.parse(
					fs.readFileSync( bookingUiFile.path, 'utf8' )
				);
				const bookingUiMessages =
					bookingUiData.locale_data?.messages || {};

				// Merge messages into app.js translation file
				for ( const [ key, value ] of Object.entries(
					bookingUiMessages
				) ) {
					if ( key !== '' && ! appMessages[ key ] ) {
						appMessages[ key ] = value;
						mergedCount++;
					}
				}

				console.log(
					`  Merged translations from ${ path.basename( source ) }`
				);
			} else {
				console.log(
					`  Skipped ${ path.basename(
						source
					) } (no JSON generated; likely no translatable strings)`
				);
			}
		}

		// Write merged translation file
		if ( mergedCount > 0 ) {
			appJsFile.data.locale_data.messages = appMessages;
			fs.writeFileSync(
				appJsFile.path,
				JSON.stringify( appJsFile.data, null, '\t' )
			);
			console.log(
				`Merged ${ mergedCount } translation entries into ${ appJsFile.filename }`
			);
			totalMergedCount += mergedCount;
		} else {
			console.log(
				'No reservation translations to merge (all translations may already be merged)'
			);
		}
	} else {
		console.log(
			'\n[Reservation Block] app.js translation file not found, skipping booking-ui merge'
		);
	}
}

// ============================================
// Part 2: Merge menu-loop/edit.js into menu-loop/index.js
// ============================================
// index.js now has a dummy translation string, so wp i18n make-json will generate a JSON file for it.
// However, edit.js is bundled into index.js, so we need to merge edit.js's translations into index.js's JSON.
const menuLoopIndexJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return (
		data.source && data.source.includes( 'src/blocks/menu-loop/index.js' )
	);
} );

const menuLoopEditJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return (
		data.source && data.source.includes( 'src/blocks/menu-loop/edit.js' )
	);
} );

if ( menuLoopIndexJsFile && menuLoopEditJsFile ) {
	console.log(
		'\n[Menu Loop Block] Merging edit.js translations into index.js...'
	);

	const indexJsData = JSON.parse(
		fs.readFileSync( menuLoopIndexJsFile.path, 'utf8' )
	);
	const editJsData = JSON.parse(
		fs.readFileSync( menuLoopEditJsFile.path, 'utf8' )
	);

	const indexMessages = indexJsData.locale_data?.messages || {};
	const editMessages = editJsData.locale_data?.messages || {};

	let mergedCount = 0;

	// Merge edit.js messages into index.js translation file
	for ( const [ key, value ] of Object.entries( editMessages ) ) {
		if ( key !== '' && ! indexMessages[ key ] ) {
			indexMessages[ key ] = value;
			mergedCount++;
		}
	}

	if ( mergedCount > 0 ) {
		indexJsData.locale_data.messages = indexMessages;
		fs.writeFileSync(
			menuLoopIndexJsFile.path,
			JSON.stringify( indexJsData, null, '\t' )
		);
		console.log(
			`Merged ${ mergedCount } translation entries from edit.js into ${ menuLoopIndexJsFile.filename }`
		);
		totalMergedCount += mergedCount;
	} else {
		console.log(
			'No menu-loop translations to merge (all translations may already be merged)'
		);
	}
} else {
	if ( ! menuLoopIndexJsFile ) {
		console.log(
			'\n[Menu Loop Block] index.js translation file not found, skipping edit.js merge'
		);
	}
	if ( ! menuLoopEditJsFile ) {
		console.log(
			'\n[Menu Loop Block] edit.js translation file not found, skipping edit.js merge'
		);
	}
}

// ============================================
// Part 3: Merge menu-card/edit.js into menu-card/index.js
// ============================================
// menu-loop と同様に、index.js にダミーの翻訳文字列があるため index.js 用の JSON が生成される。
// edit.js は index.js にバンドルされるため、edit.js の翻訳を index.js の JSON にマージする。
const menuCardIndexJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return (
		data.source && data.source.includes( 'src/blocks/menu-card/index.js' )
	);
} );

const menuCardEditJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return (
		data.source && data.source.includes( 'src/blocks/menu-card/edit.js' )
	);
} );

if ( menuCardIndexJsFile && menuCardEditJsFile ) {
	console.log(
		'\n[Menu Card Block] Merging edit.js translations into index.js...'
	);

	const indexJsData = JSON.parse(
		fs.readFileSync( menuCardIndexJsFile.path, 'utf8' )
	);
	const editJsData = JSON.parse(
		fs.readFileSync( menuCardEditJsFile.path, 'utf8' )
	);

	const indexMessages = indexJsData.locale_data?.messages || {};
	const editMessages = editJsData.locale_data?.messages || {};

	let mergedCount = 0;

	// Merge edit.js messages into index.js translation file
	for ( const [ key, value ] of Object.entries( editMessages ) ) {
		if ( key !== '' && ! indexMessages[ key ] ) {
			indexMessages[ key ] = value;
			mergedCount++;
		}
	}

	if ( mergedCount > 0 ) {
		indexJsData.locale_data.messages = indexMessages;
		fs.writeFileSync(
			menuCardIndexJsFile.path,
			JSON.stringify( indexJsData, null, '\t' )
		);
		console.log(
			`Merged ${ mergedCount } translation entries from edit.js into ${ menuCardIndexJsFile.filename }`
		);
		totalMergedCount += mergedCount;
	} else {
		console.log(
			'No menu-card translations to merge (all translations may already be merged)'
		);
	}
} else {
	if ( ! menuCardIndexJsFile ) {
		console.log(
			'\n[Menu Card Block] index.js translation file not found, skipping edit.js merge'
		);
	}
	if ( ! menuCardEditJsFile ) {
		console.log(
			'\n[Menu Card Block] edit.js translation file not found, skipping edit.js merge'
		);
	}
}

// ============================================
// Part 4: Merge reservation-button/edit.js into reservation-button/index.js
// ============================================
// menu-loop と同様、index.js にダミー翻訳文字列があり make-json が JSON を生成するが、
// 実際の翻訳は index.js にバンドルされる edit.js 側にあるため、edit.js の翻訳を
// index.js の JSON にマージする。
//
// data.source は環境により以下のいずれかの形になりうるため、PHP 側の
// filter_script_translation_file() が扱うパス variant と揃えて判定する。
//   - src/blocks/reservation-button/<file>
//   - blocks/reservation-button/<file>
//   - reservation-button/<file>
const reservationButtonSourceMatches = ( source, file ) => {
	if ( ! source ) {
		return false;
	}
	return (
		source.includes( `src/blocks/reservation-button/${ file }` ) ||
		source.includes( `blocks/reservation-button/${ file }` ) ||
		source.includes( `reservation-button/${ file }` )
	);
};

const reservationButtonIndexJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return reservationButtonSourceMatches( data.source, 'index.js' );
} );

const reservationButtonEditJsFile = jsonFiles.find( ( file ) => {
	const content = fs.readFileSync( file.path, 'utf8' );
	const data = JSON.parse( content );
	return reservationButtonSourceMatches( data.source, 'edit.js' );
} );

if ( reservationButtonIndexJsFile && reservationButtonEditJsFile ) {
	console.log(
		'\n[Reservation Button Block] Merging edit.js translations into index.js...'
	);

	const indexJsData = JSON.parse(
		fs.readFileSync( reservationButtonIndexJsFile.path, 'utf8' )
	);
	const editJsData = JSON.parse(
		fs.readFileSync( reservationButtonEditJsFile.path, 'utf8' )
	);

	const indexMessages = indexJsData.locale_data?.messages || {};
	const editMessages = editJsData.locale_data?.messages || {};

	let mergedCount = 0;

	// Merge edit.js messages into index.js translation file
	for ( const [ key, value ] of Object.entries( editMessages ) ) {
		if ( key !== '' && ! indexMessages[ key ] ) {
			indexMessages[ key ] = value;
			mergedCount++;
		}
	}

	if ( mergedCount > 0 ) {
		indexJsData.locale_data.messages = indexMessages;
		fs.writeFileSync(
			reservationButtonIndexJsFile.path,
			JSON.stringify( indexJsData, null, '\t' )
		);
		console.log(
			`Merged ${ mergedCount } translation entries from edit.js into ${ reservationButtonIndexJsFile.filename }`
		);
		totalMergedCount += mergedCount;
	} else {
		console.log(
			'No reservation-button translations to merge (all translations may already be merged)'
		);
	}
} else {
	if ( ! reservationButtonIndexJsFile ) {
		console.log(
			'\n[Reservation Button Block] index.js translation file not found, skipping edit.js merge'
		);
	}
	if ( ! reservationButtonEditJsFile ) {
		console.log(
			'\n[Reservation Button Block] edit.js translation file not found, skipping edit.js merge'
		);
	}
}

// Summary
if ( totalMergedCount > 0 ) {
	console.log(
		`\n✓ Total: Merged ${ totalMergedCount } translation entries across all blocks`
	);
} else {
	console.log(
		'\n✓ No translations to merge (all translations may already be merged)'
	);
}
