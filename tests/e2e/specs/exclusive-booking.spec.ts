// @category 人数・定員・貸し切り
import { test, expect, Page } from '@playwright/test';
import {
	wpEvalPhp,
	getStaffId,
	getStaffEnabled,
	setStaffEnabled,
	createShiftForMonth,
	getCurrentAndNextTokyoMonths,
	wpCliArgs,
	getServiceMenuId,
} from '../utils/helpers';
import { snapshotBookingFixtures } from '../utils/booking-fixture-snapshot';
test.setTimeout( 180000 );
let restoreFixtures: ( () => void ) | undefined;
test.beforeAll( () => {
	// @step 変更前の設定・投稿を控えておく
	restoreFixtures = snapshotBookingFixtures();
} );
test.afterAll( () => {
	restoreFixtures?.();
} );

test.describe( 'issue #304 自動貸切', () => {
	const EXCLUSIVE_MENU_TITLE = 'Exclusive Menu';
	let originalStaffEnabled = true;
	let exclusiveMenuId = '';

	/**
	 * 貸し切り検証用のメニュー（複数人予約ON・最大受付数3・スタッフ割当）を作成する。
	 * 同名メニューがあれば作り直す（冪等）。
	 *
	 * @return 作成したサービスメニューの post ID（数値文字列）
	 */
	function seedExclusiveMenu(): string {
		const staffId = getStaffId();
		const phpCode = `
		$staff_id = ${ Number.parseInt( staffId, 10 ) };
		$existing = get_posts( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'any',
			'title'       => '${ EXCLUSIVE_MENU_TITLE }',
			'fields'      => 'ids',
			'numberposts' => -1,
		) );
		foreach ( $existing as $eid ) {
			wp_delete_post( $eid, true );
		}
		$menu_id = wp_insert_post( array(
			'post_type'   => 'vkbm_service_menu',
			'post_status' => 'publish',
			'post_title'  => '${ EXCLUSIVE_MENU_TITLE }',
		) );
		if ( is_wp_error( $menu_id ) || ! $menu_id ) {
			echo 'Error: failed to create exclusive menu';
			return;
		}
		update_post_meta( $menu_id, '_vkbm_staff_ids', array( (int) $staff_id ) );
		update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', 1 );
		update_post_meta( $menu_id, '_vkbm_max_capacity', 3 );
		update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
		echo $menu_id;
	`;
		const result = wpEvalPhp( phpCode ).trim();
		if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
			throw new Error( `Exclusive menu seeding failed: "${ result }"` );
		}
		return result;
	}

	test.describe( '#304: 貸し切り予約', () => {
		test.beforeAll( () => {
			// 「貸し切り予約」は指名OFF＋複数人予約ON で表示・有効になる。
			originalStaffEnabled = getStaffEnabled();
			// @step 管理画面でスタッフ指名を使わない設定にしておく
			setStaffEnabled( false );
			// @step 複数人予約あり・最大 3 名・所要 60 分で、スタッフを割り当てた「Exclusive Menu」を作成しておく
			exclusiveMenuId = seedExclusiveMenu();
		} );

		test.afterAll( () => {
			// 各後始末を個別に try/catch で囲む。どれかが例外を投げても、
			// 後続の削除や setStaffEnabled の復元が飛ばないようにするため。
			if ( exclusiveMenuId ) {
				try {
					wpEvalPhp(
						`wp_delete_post( ${ Number.parseInt(
							exclusiveMenuId,
							10
						) }, true );`
					);
				} catch ( e ) {
					console.warn( 'Failed to delete exclusive menu:', e );
				}
				exclusiveMenuId = '';
			}
			// B案テストが途中で失敗しても「Exclusive Off Menu」を残さないよう、
			// 公開・下書きを問わずタイトル一致の投稿をすべて削除する（#566）。
			// 残ると担当スタッフ無しメニューとして後続 spec の予約フローを巻き込んで落とす。
			try {
				wpEvalPhp(
					`
			$ids = get_posts( array(
				'post_type'      => 'vkbm_service_menu',
				'post_status'    => 'any',
				'title'          => 'Exclusive Off Menu',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			) );
			foreach ( $ids as $id ) {
				wp_delete_post( (int) $id, true );
			}
		`
				);
			} catch ( e ) {
				console.warn(
					'Failed to delete "Exclusive Off Menu" posts:',
					e
				);
			}
			try {
				setStaffEnabled( originalStaffEnabled );
			} catch ( e ) {
				console.warn( 'Failed to restore staff_enabled:', e );
			}
		} );

		test( '貸し切り予約が入った時間帯はフロントで予約受付終了になる', async ( {
			page,
		} ) => {
			const staffId = getStaffId();
			// 翌月の中旬（15日）を対象にする（予約締切・過去日フィルタを確実に避ける）。
			// 対象月は Asia/Tokyo 基準で算出する。Node ローカル時刻（new Date().getMonth()）に
			// 依存すると、CI の Node が UTC のため JST 月初に1か月ズレ、UI（browser=Asia/Tokyo で
			// 「次の月」を押して表示する月）と seed/予約する月が食い違って失敗する（issue #324 と同根）。
			// 共通ヘルパーの翌月（[1]）を使い、UI のカレンダー月送りと常に一致させる。
			const nextTokyoMonth = getCurrentAndNextTokyoMonths()[ 1 ];
			const year = String( nextTokyoMonth.year );
			// month はゼロパディングした文字列（PHP 日時文字列 "YYYY-MM-DD HH:MM:SS" 用）。
			const month = String( nextTokyoMonth.month ).padStart( 2, '0' );
			// 対象日は 15 日固定（同じくゼロパディング）。
			const day = '15';
			// createShiftForMonth には数値の year/month を渡す。
			// @step 翌月のシフトを登録しておく
			createShiftForMonth(
				staffId,
				nextTokyoMonth.year,
				nextTokyoMonth.month
			);

			// このテスト自身でメニューの貸し切り設定を明示的に ON にする（前テストの副作用に依存しない）。
			// 単体実行・retry でも exclusive_closed を再現できるようにするため。
			// @step 「Exclusive Menu」の「貸し切り予約」をオンにしておく
			wpEvalPhp(
				`update_post_meta( ${ Number.parseInt(
					exclusiveMenuId,
					10
				) }, '_vkbm_exclusive_when_booked', true );`
			);

			// 対象日の 09:00-10:00 に「貸し切り」予約を1件投入する（残席はあるが受付停止になるはず）。
			// @step 翌月 15 日 9:00〜10:00 に、1 名の貸し切りの確定済み予約を登録しておく
			const slotDay = `${ year }-${ month }-${ day }`;
			wpEvalPhp(
				`
			$booking_id = wp_insert_post( array(
				'post_type'   => 'vkbm_booking',
				'post_status' => 'publish',
				'post_title'  => 'Exclusive E2E Booking',
			) );
			update_post_meta( $booking_id, '_vkbm_booking_service_start', '${ slotDay } 09:00:00' );
			update_post_meta( $booking_id, '_vkbm_booking_service_end', '${ slotDay } 10:00:00' );
			update_post_meta( $booking_id, '_vkbm_booking_total_end', '${ slotDay } 10:00:00' );
			update_post_meta( $booking_id, '_vkbm_booking_resource_id', ${ Number.parseInt(
				staffId,
				10
			) } );
			update_post_meta( $booking_id, '_vkbm_booking_service_id', ${ Number.parseInt(
				exclusiveMenuId,
				10
			) } );
			update_post_meta( $booking_id, '_vkbm_booking_status', 'confirmed' );
			update_post_meta( $booking_id, '_vkbm_booking_guests', 1 );
			update_post_meta( $booking_id, '_vkbm_booking_exclusive', true );
			echo $booking_id;
		`
			);

			// 別ユーザー（未ログイン）視点で予約フォームを開く。
			// @step ログインしていない状態で予約ページを開き、「Exclusive Menu」を選ぶ
			await page.context().clearCookies();
			await page.goto( '/booking/' );
			await page.waitForLoadState( 'networkidle' );

			// 予約フォームで貸し切り検証用メニューを選択する。
			// メニュー選択UIがセレクトの場合とカードの場合の双方に対応する。
			const menuSelect = page.locator( 'select' ).filter( {
				has: page.locator(
					`option:has-text("${ EXCLUSIVE_MENU_TITLE }")`
				),
			} );
			if ( ( await menuSelect.count() ) > 0 ) {
				await menuSelect
					.first()
					.selectOption( { label: EXCLUSIVE_MENU_TITLE } );
			} else {
				const card = page
					.locator( '.vkbm-menu-loop__item', {
						hasText: EXCLUSIVE_MENU_TITLE,
					} )
					.first();
				await card
					.locator( '.vkbm-menu-loop__button--reserve' )
					.first()
					.click();
			}

			// カレンダー表示を待つ。
			// @step カレンダーで「次の月」へ進み、15 日を選ぶ
			await page.waitForSelector( '.vkbm-calendar', {
				state: 'visible',
				timeout: 15000,
			} );

			// 対象は翌月のため「次の月」を1回送ってから対象日（15日）を選ぶ。
			const monthHeading = page.locator( '.vkbm-calendar__current' );
			const previousMonth = await monthHeading.innerText();
			await page.getByRole( 'button', { name: '次の月' } ).click();
			await expect( monthHeading ).not.toHaveText( previousMonth );
			await expect(
				page.locator( '.vkbm-calendar__spinner' )
			).toBeHidden();

			const dayButton = page
				.locator( '.vkbm-calendar__day', {
					hasText: new RegExp( `^${ Number( day ) }$` ),
				} )
				.first();
			await dayButton.click();

			// 09:00 のスロットが「予約受付終了」状態（is-exclusive-closed・選択不可）であることを確認する。
			// @check 9:00 の時間枠が「予約受付終了」と表示され、選べない
			const closedSlot = page
				.locator( '.vkbm-slot-list__item.is-exclusive-closed' )
				.first();
			await expect( closedSlot ).toBeVisible();
			await expect( closedSlot ).toBeDisabled();
			await expect( closedSlot ).toContainText( '予約受付終了' );
		} );
	} );
} );
test.describe( 'PR #316 予約者による貸切指定', () => {
	// 貸切料金・適用外人数の検証用パラメータ（PR 本文の確認手順に準拠）。
	const FEE_PER_PERSON = 1000; // 1人あたり貸切料金
	const FEE_EXEMPT_GUESTS = 4; // この人数以上で貸切料金を適用しない
	const MIN_CAPACITY = 2; // 最小催行人数（貸切指定の下限）
	const MAX_CAPACITY = 5; // 最大受付数

	/**
	 * フロント検証で使う対象日（東京時刻の翌月1日）を動的に算出する。
	 * 日付ハードコードは過去日化で恒常 FAIL する時限バグになるため、実行時に算出する。
	 *
	 * @return year/month（翌月）と ISO 日付（翌月1日, YYYY-MM-DD）。
	 */
	function resolveNextMonthFirstDay(): {
		year: number;
		month: number;
		iso: string;
	} {
		const parts = new Intl.DateTimeFormat( 'en', {
			timeZone: 'Asia/Tokyo',
			year: 'numeric',
			month: 'numeric',
		} ).formatToParts( new Date() );
		const curYear = Number(
			parts.find( ( p ) => p.type === 'year' )?.value
		);
		const curMonth = Number(
			parts.find( ( p ) => p.type === 'month' )?.value
		);
		// 当月(1-12)を 0-based(curMonth-1) に直し +1 した index で「翌月1日」を作る。
		const nextFirst = new Date( Date.UTC( curYear, curMonth, 1 ) );
		const year = nextFirst.getUTCFullYear();
		const month = nextFirst.getUTCMonth() + 1;
		const iso = `${ year }-${ String( month ).padStart( 2, '0' ) }-01`;
		return { year, month, iso };
	}

	const NEXT_MONTH_FIRST = resolveNextMonthFirstDay();
	const FRONT_TEST_DATE = NEXT_MONTH_FIRST.iso;
	const FRONT_TEST_YEAR = NEXT_MONTH_FIRST.year;
	const FRONT_TEST_MONTH = NEXT_MONTH_FIRST.month;

	/**
	 * 対象メニューを「ユーザー貸し切り指定が有効になる構成」にセットアップする。
	 * provider ゲート（指名OFF・複数人予約ON）＋メニューメタ（最大5・最小2・複数人予約ON）＋
	 * ユーザー貸切指定ON（単価 1000・適用外 4）。
	 *
	 * @param menuId  サービスメニューの投稿ID
	 * @param staffId 割り当てるスタッフの投稿ID
	 */
	function setupUserExclusiveMenu( menuId: string, staffId: string ): void {
		const id = Number.parseInt( menuId, 10 );
		const sid = Number.parseInt( staffId, 10 );
		const phpCode = `
		// provider ゲート: 指名OFF・予約枠の定員ON（#326 で新キー slot_capacity_enabled に改名）
		$s = get_option( 'vkbm_provider_settings', array() );
		$s['staff_enabled'] = 0;
		$s['slot_capacity_enabled'] = 1;
		unset( $s['multiple_guests_enabled'] );
		update_option( 'vkbm_provider_settings', $s );

		// メニュー: 複数人一括予約ON・最大${ MAX_CAPACITY }・最小${ MIN_CAPACITY }・所要60分・締切/事前制限なし・スタッフ割当
		update_post_meta( ${ id }, '_vkbm_max_capacity', ${ MAX_CAPACITY } );
		update_post_meta( ${ id }, '_vkbm_min_capacity', ${ MIN_CAPACITY } );
		update_post_meta( ${ id }, '_vkbm_allow_multiple_guests', '1' );
		update_post_meta( ${ id }, '_vkbm_duration_minutes', 60 );
		update_post_meta( ${ id }, '_vkbm_reservation_deadline_hours', 0 );
		update_post_meta( ${ id }, '_vkbm_max_advance_booking_days', 0 );
		update_post_meta( ${ id }, '_vkbm_staff_ids', array( ${ sid } ) );
		delete_post_meta( ${ id }, '_vkbm_fixed_start_times' );
		// 料金区分は使わない（基本料金×人数の通常メニュー）。区分があると人数UIが変わるため削除する。
		delete_post_meta( ${ id }, '_vkbm_price_tiers' );

		// ユーザー貸し切り指定ON（単価・適用外人数）。
		update_post_meta( ${ id }, '_vkbm_exclusive_user_selectable', true );
		update_post_meta( ${ id }, '_vkbm_exclusive_fee_per_person', ${ FEE_PER_PERSON } );
		update_post_meta( ${ id }, '_vkbm_exclusive_fee_exempt_guests', ${ FEE_EXEMPT_GUESTS } );
		echo 'ok';
	`;
		wpEvalPhp( phpCode );
	}

	/**
	 * 対象月のシフト（毎日 09:00-18:00 open）を用意する（翌月分を補う）。
	 *
	 * @param staffId スタッフの投稿ID
	 * @param year    対象年
	 * @param month   対象月（1-12）
	 */
	function ensureShiftForMonth(
		staffId: string,
		year: number,
		month: number
	): void {
		const sid = Number.parseInt( staffId, 10 );
		const y = Number.parseInt( String( year ), 10 );
		const m = Number.parseInt( String( month ), 10 );
		const phpCode = `
		$resource_id = ${ sid };
		$year = ${ y };
		$month = ${ m };
		$days_in_month = (int) date( 't', mktime( 0, 0, 0, $month, 1, $year ) );
		$days = array();
		for ( $d = 1; $d <= $days_in_month; $d++ ) {
			$days[ $d ] = array(
				'status' => 'open',
				'slots'  => array( array( 'start' => '09:00', 'end' => '18:00' ) ),
			);
		}
		$existing = get_posts( array(
			'post_type'   => 'vkbm_shift',
			'post_status' => 'any',
			'meta_query'  => array(
				array( 'key' => '_vkbm_shift_resource_id', 'value' => $resource_id ),
				array( 'key' => '_vkbm_shift_year', 'value' => $year ),
				array( 'key' => '_vkbm_shift_month', 'value' => $month ),
			),
			'fields'      => 'ids',
		) );
		if ( ! empty( $existing ) ) {
			$post_id = $existing[0];
			update_post_meta( $post_id, '_vkbm_shift_days', $days );
		} else {
			$post_id = wp_insert_post( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'publish',
				'post_title'  => sprintf( '%d-%02d Staff %d', $year, $month, $resource_id ),
			) );
			update_post_meta( $post_id, '_vkbm_shift_resource_id', $resource_id );
			update_post_meta( $post_id, '_vkbm_shift_year', $year );
			update_post_meta( $post_id, '_vkbm_shift_month', $month );
			update_post_meta( $post_id, '_vkbm_shift_days', $days );
		}
		echo $post_id;
	`;
		wpEvalPhp( phpCode );
	}

	/**
	 * vkbm_booking を1件作成して特定スロットに予約人数を投入する。
	 * 値はすべて整数・固定書式の文字列のみ埋め込む（PHP 脱出リスクを排除）。
	 *
	 * @param serviceId サービスメニューID
	 * @param staffId   スタッフID
	 * @param date      対象日（Y-m-d）
	 * @param startTime 開始時刻（HH:MM）
	 * @param endTime   終了時刻（HH:MM）
	 * @param guests    予約人数
	 * @param exclusive 貸し切りフラグ（true で _vkbm_booking_exclusive を付与）
	 * @return 作成した予約の投稿ID
	 */
	function createBooking(
		serviceId: string,
		staffId: string,
		date: string,
		startTime: string,
		endTime: string,
		guests: number,
		exclusive: boolean
	): string {
		const svc = Number.parseInt( serviceId, 10 );
		const sid = Number.parseInt( staffId, 10 );
		const g = Number.parseInt( String( guests ), 10 );
		if ( ! /^\d{4}-\d{2}-\d{2}$/.test( date ) ) {
			throw new Error( `Invalid date: ${ date }` );
		}
		if (
			! /^\d{2}:\d{2}$/.test( startTime ) ||
			! /^\d{2}:\d{2}$/.test( endTime )
		) {
			throw new Error( `Invalid time: ${ startTime }-${ endTime }` );
		}
		const exclusiveLine = exclusive
			? `update_post_meta( $bid, '_vkbm_booking_exclusive', true );`
			: '';
		const phpCode = `
		$bid = wp_insert_post( array(
			'post_type'   => 'vkbm_booking',
			'post_status' => 'publish',
			'post_title'  => 'E2E PR316 booking',
		) );
		update_post_meta( $bid, '_vkbm_booking_service_start', '${ date } ${ startTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_service_end', '${ date } ${ endTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_total_end', '${ date } ${ endTime }:00' );
		update_post_meta( $bid, '_vkbm_booking_resource_id', ${ sid } );
		update_post_meta( $bid, '_vkbm_booking_service_id', ${ svc } );
		update_post_meta( $bid, '_vkbm_booking_guests', ${ g } );
		update_post_meta( $bid, '_vkbm_booking_status', 'confirmed' );
		${ exclusiveLine }
		echo $bid;
	`;
		return wpEvalPhp( phpCode );
	}

	/**
	 * テストで作成した vkbm_booking を全削除する（テスト間の干渉防止）。
	 */
	function deleteAllBookings(): void {
		const ids = wpCliArgs( [
			'post',
			'list',
			'--post_type=vkbm_booking',
			'--post_status=any',
			'--format=ids',
		] ).trim();
		if ( ids ) {
			wpCliArgs( [
				'post',
				'delete',
				...ids.split( /\s+/ ).filter( Boolean ),
				'--force',
			] );
		}
	}

	/**
	 * 共有フィクスチャ汚染防止用のスナップショット文字列を保持する。
	 * beforeAll で取得し afterAll で復元する（後続 spec へ provider 設定・メニューメタを引き継がせない）。
	 */
	let providerSettingsSnapshot = '';
	const menuMetaSnapshot: Record< string, string > = {};

	/**
	 * provider 設定（vkbm_provider_settings オプション）全体を base64 シリアライズして退避する。
	 * staff_enabled / slot_capacity_enabled など spec が触る全項目をまとめて元へ戻すため、
	 * 個別キーではなくオプション全体をスナップショットする。
	 */
	function snapshotProviderSettings(): void {
		providerSettingsSnapshot = wpEvalPhp(
			`echo base64_encode( maybe_serialize( get_option( 'vkbm_provider_settings', array() ) ) );`
		).trim();
	}

	/**
	 * snapshotProviderSettings() で退避した provider 設定をそのまま書き戻す。
	 */
	function restoreProviderSettings(): void {
		if ( '' === providerSettingsSnapshot ) {
			return;
		}
		wpEvalPhp(
			`update_option( 'vkbm_provider_settings', maybe_unserialize( base64_decode( '${ providerSettingsSnapshot }' ) ) );`
		);
	}

	/**
	 * 対象メニュー投稿の全 postmeta を base64 シリアライズして退避する。
	 * setupUserExclusiveMenu()/savePostViaEditor() が共有メニューのメタを永続変更するため、
	 * 全メタを退避し afterAll で完全復元して後続 spec への汚染を防ぐ。
	 *
	 * @param menuId サービスメニューの投稿ID（数値文字列）
	 */
	function snapshotMenuMeta( menuId: string ): void {
		const id = Number.parseInt( menuId, 10 );
		menuMetaSnapshot[ menuId ] = wpEvalPhp(
			`echo base64_encode( maybe_serialize( get_post_meta( ${ id } ) ) );`
		).trim();
	}

	/**
	 * snapshotMenuMeta() で退避した postmeta を完全復元する。
	 * 既存メタを一旦全削除してから退避値を書き戻し、spec 実行中に増えたメタも残さない。
	 *
	 * @param menuId サービスメニューの投稿ID（数値文字列）
	 */
	function restoreMenuMeta( menuId: string ): void {
		const snap = menuMetaSnapshot[ menuId ];
		if ( ! snap ) {
			return;
		}
		const id = Number.parseInt( menuId, 10 );
		// 現在のメタを全削除 → 退避時点の値（get_post_meta の単一メタは配列で返るため [0] を書き戻す）を再投入する。
		wpEvalPhp(
			`
		$id = ${ id };
		$saved = maybe_unserialize( base64_decode( '${ snap }' ) );
		$current = get_post_meta( $id );
		if ( is_array( $current ) ) {
			foreach ( array_keys( $current ) as $k ) { delete_post_meta( $id, $k ); }
		}
		if ( is_array( $saved ) ) {
			foreach ( $saved as $k => $vals ) {
				if ( is_array( $vals ) ) {
					foreach ( $vals as $v ) { add_post_meta( $id, $k, maybe_unserialize( $v ) ); }
				}
			}
		}
		echo 'restored';
		`
		);
	}

	/**
	 * spec が用意する対象月シフトの、変更前状態を退避するスナップショット。
	 * existed=false の場合は ensureShiftForMonth が新規作成した shift を afterAll で削除し、
	 * existed=true の場合は退避した _vkbm_shift_days を書き戻して元の内容へ戻す。
	 */
	let shiftSnapshot: {
		staffId: string;
		year: number;
		month: number;
		postId: string;
		existed: boolean;
		daysB64: string;
	} | null = null;

	/**
	 * 対象（スタッフ・年月）のシフトの現状を退避する。ensureShiftForMonth を呼ぶ前に実行すること。
	 *
	 * @param staffId スタッフの投稿ID（数値文字列）
	 * @param year    対象年
	 * @param month   対象月（1-12）
	 */
	function snapshotShiftForMonth(
		staffId: string,
		year: number,
		month: number
	): void {
		const sid = Number.parseInt( staffId, 10 );
		const y = Number.parseInt( String( year ), 10 );
		const m = Number.parseInt( String( month ), 10 );
		// 既存シフトがあれば post_id と _vkbm_shift_days を base64 退避、無ければ existed=0 を返す。
		const out = wpEvalPhp(
			`
		$ex = get_posts( array(
			'post_type'   => 'vkbm_shift',
			'post_status' => 'any',
			'meta_query'  => array(
				array( 'key' => '_vkbm_shift_resource_id', 'value' => ${ sid } ),
				array( 'key' => '_vkbm_shift_year', 'value' => ${ y } ),
				array( 'key' => '_vkbm_shift_month', 'value' => ${ m } ),
			),
			'fields'      => 'ids',
		) );
		if ( ! empty( $ex ) ) {
			$pid = (int) $ex[0];
			$days = get_post_meta( $pid, '_vkbm_shift_days', true );
			echo '1|' . $pid . '|' . base64_encode( maybe_serialize( $days ) );
		} else {
			echo '0||';
		}
		`
		).trim();
		const [ existedFlag, postId, daysB64 ] = out.split( '|' );
		shiftSnapshot = {
			staffId,
			year: y,
			month: m,
			postId: postId || '',
			existed: existedFlag === '1',
			daysB64: daysB64 || '',
		};
	}

	/**
	 * snapshotShiftForMonth() で退避したシフトを復元する。
	 * 既存していたら退避した日別データを書き戻し、無かったら ensureShiftForMonth が作った shift を削除する。
	 */
	function restoreShiftForMonth(): void {
		if ( ! shiftSnapshot ) {
			return;
		}
		const snap = shiftSnapshot;
		const sid = Number.parseInt( snap.staffId, 10 );
		if ( snap.existed && snap.postId ) {
			// 既存シフトの _vkbm_shift_days を退避値へ戻す。
			wpEvalPhp(
				`update_post_meta( ${ Number.parseInt(
					snap.postId,
					10
				) }, '_vkbm_shift_days', maybe_unserialize( base64_decode( '${
					snap.daysB64
				}' ) ) );`
			);
		} else {
			// spec が新規作成したシフトを削除する（対象スタッフ・年月で検索して force delete）。
			wpEvalPhp(
				`
			$ex = get_posts( array(
				'post_type'   => 'vkbm_shift',
				'post_status' => 'any',
				'meta_query'  => array(
					array( 'key' => '_vkbm_shift_resource_id', 'value' => ${ sid } ),
					array( 'key' => '_vkbm_shift_year', 'value' => ${ snap.year } ),
					array( 'key' => '_vkbm_shift_month', 'value' => ${ snap.month } ),
				),
				'fields'      => 'ids',
			) );
			foreach ( $ex as $pid ) { wp_delete_post( (int) $pid, true ); }
			echo 'cleaned';
			`
			);
		}
		shiftSnapshot = null;
	}

	/**
	 * カレンダーの月送り後、非同期の日別空き取得（calendar-meta）の完了を
	 * 固定スリープではなく決定的シグナルで待つ（#312 の selectAvailableCalendarDay と同方針）。
	 *
	 * 月送りボタン押下 → スピナー（calendarLoading 中のみ描画）の detach 待ち →
	 * 空き枠のある日（--available。data ロード済みでしか付かない class）の出現待ち、で収束を保証する。
	 * 環境差で揺れる waitForTimeout(1000) を排し、フレークを防ぐ。
	 *
	 * @param page Playwright Page
	 */
	async function goToNextMonthLoaded( page: Page ): Promise< void > {
		const nextBtn = page.locator( '.vkbm-calendar__nav' ).last();
		if ( ( await nextBtn.count() ) === 0 ) {
			return;
		}
		// 月送りで再取得される calendar-meta レスポンスをクリック前から待ち受ける（取りこぼし防止）。
		const metaResponse = page
			.waitForResponse(
				( res ) =>
					/calendar-meta/.test( res.url() ) && res.status() === 200,
				{ timeout: 15000 }
			)
			.catch( () => null );
		await nextBtn.click();
		// レスポンス着信を待つ（タイミングで取りこぼしても後続の --available 出現待ちで担保）。
		await metaResponse;
		// ローディングスピナーが消える（calendarLoading=false）のを待つ。未出現でも可。
		await page
			.locator( '.vkbm-calendar__spinner' )
			.waitFor( { state: 'detached', timeout: 15000 } )
			.catch( () => {
				// 既に detach 済み・未出現でも最終判定は --available 出現待ちで行う。
			} );
		// 空き枠のある日が出現する（= 月のデータがロード済み）まで待つ。
		await expect
			.poll(
				async () =>
					page.locator( '.vkbm-calendar__day--available' ).count(),
				{ timeout: 15000 }
			)
			.toBeGreaterThan( 0 );
	}

	/**
	 * フロント予約画面で、対象メニュー → 翌月1日 → 最初の空きスロットまで進めて
	 * プランサマリー（人数入力・貸切チェックを含む領域）を表示する。
	 * 「貸し切りにする」チェックは人数入力の直下、selectedSlot がある時に現れる。
	 *
	 * @param page Playwright Page
	 */
	async function gotoFrontSlotSummary( page: Page ): Promise< void > {
		await page.goto( '/booking/' );
		await page.waitForLoadState( 'domcontentloaded' );

		// メニューカードの「予約に進む」をクリック（a タグのこともあるため role に依存しない）。
		// 先頭カードではなく data-menu-id で「Service Menu 1」を指定する（#566）。
		const menuId = getServiceMenuId();
		const reserveLink = page
			.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
			)
			.first();
		await reserveLink.waitFor( { state: 'visible', timeout: 15000 } );
		await reserveLink.click();

		// カレンダー描画待ち。
		await page
			.locator( '.vkbm-calendar' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );

		// 翌月へ1回送る（固定スリープではなく calendar-meta 取得完了を待つ）。
		await goToNextMonthLoaded( page );

		// 翌月1日（ラベル「1」・当月内・予約可能）を選ぶ。
		await page
			.locator( '.vkbm-calendar__day--available' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		const dayOne = page
			.locator(
				'.vkbm-calendar__day--available:not(.vkbm-calendar__day--muted)'
			)
			.filter( {
				has: page
					.locator( '.vkbm-calendar__day-label' )
					.filter( { hasText: /^1$/ } ),
			} );
		await dayOne.first().click();

		// スロット一覧描画待ち → 最初の空きスロットを選択する。
		await page
			.locator( '.vkbm-slot-list__item' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		await page
			.locator( '.vkbm-slot-list__item:not([disabled])' )
			.first()
			.click();
	}

	// =====================================================================
	// B/C/D. フロント予約画面・サーバ側ガード
	// =====================================================================
	test.describe( 'PR #316: B/C/D. フロント貸切指定・料金加算・受付停止', () => {
		let menuId: string;
		let staffId: string;

		test.beforeAll( () => {
			// @step 既存のスタッフとサービスメニューを1つずつ使う（基本設定・メニューの設定・翌月のシフトは控えておき、最後に戻す）
			staffId = getStaffId();
			menuId = getServiceMenuId();
			// 共有フィクスチャ（provider 設定・メニューメタ・対象月シフト）を変更前に全退避する。
			snapshotProviderSettings();
			snapshotMenuMeta( menuId );
			snapshotShiftForMonth( staffId, FRONT_TEST_YEAR, FRONT_TEST_MONTH );

			// @step 基本設定で指名機能を「無効」、予約枠の定員を「有効」にし、メニューを最大 5 名・最小催行 2 名・所要 60 分・複数人予約あり・貸切指定あり（貸切料金 1,000円/人・無料になる申込人数 4 名）にしておく
			setupUserExclusiveMenu( menuId, staffId );
			// @step スタッフの翌月のシフトを毎日 9:00〜18:00 で入れ、既存の予約をすべて消しておく
			ensureShiftForMonth( staffId, FRONT_TEST_YEAR, FRONT_TEST_MONTH );
			deleteAllBookings();
			wpCliArgs( [ 'transient', 'delete', '--all' ], { stdio: 'pipe' } );
		} );

		test.afterAll( () => {
			// spec が作成した予約を削除し、退避したシフト・メニューメタ・provider 設定を完全復元する。
			deleteAllBookings();
			restoreShiftForMonth();
			restoreMenuMeta( menuId );
			restoreProviderSettings();
		} );

		test( 'PR #316: 貸切料金の加算と免除人数の境界', async ( { page } ) => {
			await test.step( 'B-1/B-2: 空き枠で貸切チェックが有効表示され、ON で貸切料金行が加算される', async () => {
				// @step 予約をすべて消しておく
				deleteAllBookings();
				wpCliArgs( [ 'transient', 'delete', '--all' ], {
					stdio: 'pipe',
				} );

				// @step 予約ページでメニューの「予約に進む」を押し、翌月1日を選んで、最初の空いている時間枠を選ぶ
				await gotoFrontSlotSummary( page );

				// 人数入力を 2（最小催行人数）にする。
				// @step 人数に 2 を入れる
				const guestsInput = page.locator( '#vkbm-reservation-guests' );
				await guestsInput.waitFor( {
					state: 'visible',
					timeout: 15000,
				} );
				await guestsInput.fill( '2' );

				// 貸切チェックが有効（disabled でない）で表示される。
				// @check 「この時間帯を貸切にする」のチェックボックスが表示され、選べる状態になっている
				const checkbox = page.locator(
					'.vkbm-plan-summary__exclusive-checkbox'
				);
				await expect( checkbox ).toBeVisible();
				await expect( checkbox ).toBeEnabled();

				// チェックを入れる → 貸切料金行が現れて加算される（1000×2=2000）。
				// @step 「この時間帯を貸切にする」にチェックを入れる
				await checkbox.check();
				// @check 料金の内訳に貸切料金の行が出て、2,000円（1,000円 × 2 名）が加算され、読み上げソフトにも変化が伝わる
				const feeLive = page.locator(
					'.vkbm-plan-summary__exclusive-fee-live'
				);
				// aria-live="polite" 領域であること。
				await expect( feeLive ).toHaveAttribute(
					'aria-live',
					'polite'
				);
				const feeValue = page.locator(
					'.vkbm-plan-summary__exclusive-fee-value'
				);
				await expect( feeValue ).toBeVisible();
				// 通貨記号に依存せず数値「2,000」または「2000」を含むことを確認する。
				await expect( feeValue ).toContainText( /2[,，]?000/ );

				await page.screenshot( {
					path: 'tests/e2e/screenshots/pr-316/after-front-exclusive-fee-on.png',
					fullPage: true,
				} );
			} );
			await test.step( 'B-3: 適用外人数（4名）到達で ¥0 ＋「4名以上のお申し込みのため貸切料金はかかりません」', async () => {
				// @step 人数に 2 を入れ、「この時間帯を貸切にする」にチェックを入れる
				const guestsInput = page.locator( '#vkbm-reservation-guests' );
				await guestsInput.waitFor( {
					state: 'visible',
					timeout: 15000,
				} );
				await guestsInput.fill( '2' );

				const checkbox = page.locator(
					'.vkbm-plan-summary__exclusive-checkbox'
				);
				await checkbox.check();

				// 2名のときは加算（2000）。
				// @check 貸切料金が 2,000円になる
				const feeValue = page.locator(
					'.vkbm-plan-summary__exclusive-fee-value'
				);
				await expect( feeValue ).toContainText( /2[,，]?000/ );

				// 人数を 4（適用外人数）にする → ¥0 ＋ 注記に切替（行は消えない）。
				// @step 人数を 4 に変える
				await guestsInput.fill( '4' );
				// @check 貸切料金の行は残ったまま ¥0 になり、「4名以上のお申し込みのため貸切料金はかかりません」の注記が出る
				const mutedValue = page.locator(
					'.vkbm-plan-summary__exclusive-fee-value--muted'
				);
				await expect( mutedValue ).toBeVisible();
				// 「4名以上...貸切料金はかかりません」の注記が出る。
				const feeNote = page.locator(
					'.vkbm-plan-summary__exclusive-fee-note'
				);
				await expect( feeNote ).toContainText( '4' );
				await expect( feeNote ).toContainText(
					'貸切料金はかかりません'
				);

				// 人数を 3 に戻す → 1000×3=3000 が再加算される。
				// @step 人数を 3 に戻す
				await guestsInput.fill( '3' );
				// @check 貸切料金が 3,000円（1,000円 × 3 名）になる
				await expect(
					page.locator( '.vkbm-plan-summary__exclusive-fee-value' )
				).toContainText( /3[,，]?000/ );

				await page.screenshot( {
					path: 'tests/e2e/screenshots/pr-316/after-front-exclusive-exempt.png',
					fullPage: true,
				} );
			} );
		} );

		test( 'C: 既存予約のある枠では貸切チェックが無効化＋理由テキスト表示', async ( {
			page,
		} ) => {
			// @step 予約をすべて消し、翌月1日の 9:00〜10:00 に1名の通常の予約を入れておく
			deleteAllBookings();
			// 対象日の 09:00-10:00 に通常予約を1件入れる（残席はあるが既存予約あり）。
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				'09:00',
				'10:00',
				1,
				false
			);
			wpCliArgs( [ 'transient', 'delete', '--all' ], { stdio: 'pipe' } );

			// @step 予約ページでメニューの「予約に進む」を押し、翌月1日を選んで、最初の空いている時間枠を選ぶ
			await gotoFrontSlotSummary( page );

			// @step 人数に 2 を入れる
			const guestsInput = page.locator( '#vkbm-reservation-guests' );
			await guestsInput.waitFor( { state: 'visible', timeout: 15000 } );
			await guestsInput.fill( '2' );

			// 貸切チェックは表示されるが無効化されている。
			// @check 「この時間帯を貸切にする」のチェックボックスは表示されるが、選べない
			const checkbox = page.locator(
				'.vkbm-plan-summary__exclusive-checkbox'
			);
			await expect( checkbox ).toBeVisible();
			await expect( checkbox ).toBeDisabled();

			// 理由テキストが表示される（色だけでなくテキストで明示）。
			// @check 選べない理由として「既にご予約があるため」の文言が表示される
			const disabledNote = page.locator(
				'.vkbm-plan-summary__exclusive-note--disabled'
			);
			await expect( disabledNote ).toBeVisible();
			await expect( disabledNote ).toContainText(
				'既にご予約があるため'
			);

			await page.screenshot( {
				path: 'tests/e2e/screenshots/pr-316/after-front-exclusive-occupied.png',
				fullPage: true,
			} );
		} );

		test( 'D: 貸切確定済みの枠は受付停止（is-exclusive-closed・選択不可・予約受付終了）', async ( {
			page,
			request,
		} ) => {
			// @step 予約をすべて消し、翌月1日の 9:00〜10:00 に2名の貸切の予約を入れておく
			deleteAllBookings();
			// 対象日の 09:00-10:00 に「貸切」予約を1件入れる（残席はあるが受付停止になるはず）。
			createBooking(
				menuId,
				staffId,
				FRONT_TEST_DATE,
				'09:00',
				'10:00',
				2,
				true
			);
			wpCliArgs( [ 'transient', 'delete', '--all' ], { stdio: 'pipe' } );

			// availabilities REST（公開エンドポイント）を直接叩いて該当スロットが exclusive_closed であることを確認する。
			// resource_id は渡さない（指名OFF＝自動割り当ての実フロントと同じ経路にする）。
			// resource_id を渡すと指名（staff-preferred）扱いで貸切枠がスキップされ受付停止枠が一覧から消えるため。
			// @step 翌月1日の空き状況（公開の REST API）を開く
			const res = await request.get(
				`/wp-json/vkbm/v1/availabilities?menu_id=${ Number.parseInt(
					menuId,
					10
				) }&date=${ FRONT_TEST_DATE }&timezone=Asia/Tokyo`
			);
			// @check 9:00 の枠が貸切により受付を止めた枠として返る
			expect( res.ok() ).toBeTruthy();
			const body = await res.json();
			const bodyStr = JSON.stringify( body );
			// 09:00 枠が exclusive_closed=true として返ること（貸切による受付停止）。
			expect( bodyStr ).toContain( '"exclusive_closed":true' );

			// 実機: 09:00 枠が「予約受付終了」状態（is-exclusive-closed・選択不可）であること。
			// @step ログアウトした状態で予約ページを開き、メニューの「予約に進む」を押して、翌月1日を選ぶ
			await page.context().clearCookies();
			await gotoFrontSlotSummaryUntilSlots( page );
			// @check 9:00 の時間枠が「予約受付終了」と表示され、選べない
			const closedSlot = page
				.locator( '.vkbm-slot-list__item.is-exclusive-closed' )
				.first();
			await expect( closedSlot ).toBeVisible();
			await expect( closedSlot ).toBeDisabled();
			await expect( closedSlot ).toContainText( '予約受付終了' );
		} );
	} );

	/**
	 * D の実機確認用：メニュー → 翌月1日 → スロット一覧までを表示する（スロット選択はしない）。
	 * gotoFrontSlotSummary はスロットをクリックしてしまうため、受付終了枠の確認では一覧表示までに留める。
	 *
	 * @param page Playwright Page
	 */
	async function gotoFrontSlotSummaryUntilSlots(
		page: Page
	): Promise< void > {
		await page.goto( '/booking/' );
		await page.waitForLoadState( 'domcontentloaded' );
		// 先頭カードではなく data-menu-id で「Service Menu 1」を指定する（#566）。
		const menuId = getServiceMenuId();
		const reserveLink = page
			.locator(
				`.vkbm-menu-loop__item[data-menu-id="${ menuId }"] .vkbm-menu-loop__button--reserve`
			)
			.first();
		await reserveLink.waitFor( { state: 'visible', timeout: 15000 } );
		await reserveLink.click();
		await page
			.locator( '.vkbm-calendar' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		// 翌月へ1回送る（固定スリープではなく calendar-meta 取得完了を待つ）。
		await goToNextMonthLoaded( page );
		await page
			.locator( '.vkbm-calendar__day--available' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
		const dayOne = page
			.locator(
				'.vkbm-calendar__day--available:not(.vkbm-calendar__day--muted)'
			)
			.filter( {
				has: page
					.locator( '.vkbm-calendar__day-label' )
					.filter( { hasText: /^1$/ } ),
			} );
		await dayOne.first().click();
		await page
			.locator( '.vkbm-slot-list__item' )
			.first()
			.waitFor( { state: 'visible', timeout: 15000 } );
	}

	// =====================================================================
	// #440: 指名を使うメニューの「指名なし」枠における
	// 「予約者による貸切指定」チェックの有効/無効判定（#440）。
	//
	// 担当A・Bがいる指名メニューで、Aにだけ貸切予約が入っている「指名なし」枠は、
	// Bが空いているため引き続き選択・貸切指定できるはず（remaining ベースの判定）。
	// booked_guests（全担当合計）で判定すると、Aの1件だけで貸切チェックが無効化されてしまう
	// 不具合があった。
	//
	// 担当A・Bともに貸切予約で埋まった枠は、指名なしでも受付停止（カレンダー日単位で
	// disabled）になることも回帰確認する。
	// =====================================================================
	test.describe( 'PR #316 / #440: 指名を使うメニューの「指名なし」枠での貸切指定チェック', () => {
		const MENU_TITLE = 'Nomination Exclusive Checkbox Menu';
		const STAFF_A_TITLE = 'Nomination Exclusive Checkbox Staff A';
		const STAFF_B_TITLE = 'Nomination Exclusive Checkbox Staff B';
		// 他 spec のシフト・予約と衝突しないよう、月の後半の固定日を使う。
		const TARGET_DAY = 22;
		const SLOT_START = '10:00';
		const SLOT_END = '11:00';

		let staffAId = '';
		let staffBId = '';
		let menuId = '';
		let dateStr = '';

		/**
		 * 検証用スタッフを作成する（同名の既存スタッフがあれば作り直す。冪等）。
		 *
		 * @param title スタッフのタイトル
		 * @return 作成したスタッフの post ID（数値文字列）
		 */
		function seedExclusiveCheckboxStaff( title: string ): string {
			const phpCode = `
				$existing = get_posts( array(
					'post_type'   => 'vkbm_resource',
					'post_status' => 'any',
					'title'       => '${ title }',
					'fields'      => 'ids',
					'numberposts' => -1,
				) );
				foreach ( $existing as $eid ) {
					wp_delete_post( $eid, true );
				}
				$staff_id = wp_insert_post( array(
					'post_type'   => 'vkbm_resource',
					'post_status' => 'publish',
					'post_title'  => '${ title }',
				) );
				if ( is_wp_error( $staff_id ) || ! $staff_id ) {
					echo 'Error: failed to create staff';
					return;
				}
				echo $staff_id;
			`;
			const result = wpEvalPhp( phpCode ).trim();
			if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
				throw new Error( `Staff seeding failed: "${ result }"` );
			}
			return result;
		}

		/**
		 * 指名を使う検証用メニュー（担当A・B、複数人一括予約ON、予約者による貸切指定ON）を
		 * 作成する（同名の既存メニューがあれば作り直す。冪等）。最少催行人数は未設定（0＝制約なし）
		 * のまま残し、貸切指定チェックの有効/無効判定が人数条件に左右されないようにする。
		 *
		 * @return 作成したサービスメニューの post ID（数値文字列）
		 */
		function seedExclusiveCheckboxMenu(): string {
			const staffAInt = Number.parseInt( staffAId, 10 );
			const staffBInt = Number.parseInt( staffBId, 10 );
			const phpCode = `
				$staff_a = ${ staffAInt };
				$staff_b = ${ staffBInt };

				$existing = get_posts( array(
					'post_type'   => 'vkbm_service_menu',
					'post_status' => 'any',
					'title'       => '${ MENU_TITLE }',
					'fields'      => 'ids',
					'numberposts' => -1,
				) );
				foreach ( $existing as $eid ) {
					wp_delete_post( $eid, true );
				}
				$menu_id = wp_insert_post( array(
					'post_type'   => 'vkbm_service_menu',
					'post_status' => 'publish',
					'post_title'  => '${ MENU_TITLE }',
				) );
				if ( is_wp_error( $menu_id ) || ! $menu_id ) {
					echo 'Error: failed to create menu';
					return;
				}
				// このメニューは指名を使う（既定＝使う。_vkbm_disable_nomination は保存しない）。
				update_post_meta( $menu_id, '_vkbm_staff_ids', array( $staff_a, $staff_b ) );
				update_post_meta( $menu_id, '_vkbm_allow_multiple_guests', true );
				update_post_meta( $menu_id, '_vkbm_max_capacity', 2 );
				update_post_meta( $menu_id, '_vkbm_base_price', 1000 );
				update_post_meta( $menu_id, '_vkbm_duration_minutes', 60 );
				update_post_meta( $menu_id, '_vkbm_exclusive_user_selectable', true );
				delete_post_meta( $menu_id, '_vkbm_exclusive_when_booked' );
				delete_post_meta( $menu_id, '_vkbm_min_capacity' );
				echo $menu_id;
			`;
			const result = wpEvalPhp( phpCode ).trim();
			if ( ! /^\d+$/.test( result ) || Number( result ) <= 0 ) {
				throw new Error( `Menu seeding failed: "${ result }"` );
			}
			return result;
		}

		/**
		 * 対象日1日だけ、1スロット（SLOT_START〜SLOT_END）だけのシフトを作成する（冪等）。
		 * `createShiftForMonth`（終日営業）を使うと、その日の候補スロットが複数になり
		 * 「10:00」のスロットを一意に掴めなくなるため、日・スロットを絞った専用シフトにする。
		 *
		 * @param staffId 対象スタッフの post ID（数値文字列）
		 * @param year    対象年
		 * @param month   対象月（1-12）
		 * @param day     対象日
		 */
		function seedNarrowDayShift(
			staffId: string,
			year: number,
			month: number,
			day: number
		): void {
			const sid = Number.parseInt( staffId, 10 );
			const phpCode = `
				$resource_id = ${ sid };
				$year = ${ year };
				$month = ${ month };
				$day = ${ day };
				$days = array(
					$day => array(
						'status' => 'open',
						'slots'  => array( array( 'start' => '${ SLOT_START }', 'end' => '${ SLOT_END }' ) ),
					),
				);
				$existing = get_posts( array(
					'post_type'   => 'vkbm_shift',
					'post_status' => 'any',
					'meta_query'  => array(
						array( 'key' => '_vkbm_shift_resource_id', 'value' => $resource_id ),
						array( 'key' => '_vkbm_shift_year', 'value' => $year ),
						array( 'key' => '_vkbm_shift_month', 'value' => $month ),
					),
					'fields'      => 'ids',
				) );
				if ( ! empty( $existing ) ) {
					update_post_meta( $existing[0], '_vkbm_shift_days', $days );
				} else {
					$post_id = wp_insert_post( array(
						'post_type'   => 'vkbm_shift',
						'post_status' => 'publish',
						'post_title'  => sprintf( '%d-%02d Staff %d (exclusive checkbox)', $year, $month, $resource_id ),
					) );
					update_post_meta( $post_id, '_vkbm_shift_resource_id', $resource_id );
					update_post_meta( $post_id, '_vkbm_shift_year', $year );
					update_post_meta( $post_id, '_vkbm_shift_month', $month );
					update_post_meta( $post_id, '_vkbm_shift_days', $days );
				}
			`;
			wpEvalPhp( phpCode );
		}

		test.beforeAll( () => {
			// 共有の provider 設定を変更前に全退避する（他 spec を汚染しない）。
			// @step 基本設定で指名機能を「有効」、予約枠の定員を「有効」にしておく（元の設定は控えて、最後に戻す）
			snapshotProviderSettings();
			wpEvalPhp( `
				$s = get_option( 'vkbm_provider_settings', array() );
				$s['staff_enabled'] = 1;
				$s['slot_capacity_enabled'] = 1;
				unset( $s['multiple_guests_enabled'] );
				update_option( 'vkbm_provider_settings', $s );
			` );

			// @step スタッフ A・B を作り、A・B を担当にした、指名を使うメニュー（複数人予約あり・最大 2 名・貸切指定あり・最小催行人数なし）を作っておく
			staffAId = seedExclusiveCheckboxStaff( STAFF_A_TITLE );
			staffBId = seedExclusiveCheckboxStaff( STAFF_B_TITLE );
			menuId = seedExclusiveCheckboxMenu();

			// @step スタッフ A・B の翌月22日に、10:00〜11:00 の時間枠だけのシフトを入れておく
			const nextTokyoMonth = getCurrentAndNextTokyoMonths()[ 1 ];
			dateStr = `${ nextTokyoMonth.year }-${ String(
				nextTokyoMonth.month
			).padStart( 2, '0' ) }-${ String( TARGET_DAY ).padStart(
				2,
				'0'
			) }`;
			seedNarrowDayShift(
				staffAId,
				nextTokyoMonth.year,
				nextTokyoMonth.month,
				TARGET_DAY
			);
			seedNarrowDayShift(
				staffBId,
				nextTokyoMonth.year,
				nextTokyoMonth.month,
				TARGET_DAY
			);
		} );

		test.afterAll( () => {
			deleteAllBookings();
			if ( menuId ) {
				wpCliArgs( [ 'post', 'delete', menuId, '--force' ], {
					stdio: 'ignore',
				} );
			}
			if ( staffAId ) {
				wpCliArgs( [ 'post', 'delete', staffAId, '--force' ], {
					stdio: 'ignore',
				} );
			}
			if ( staffBId ) {
				wpCliArgs( [ 'post', 'delete', staffBId, '--force' ], {
					stdio: 'ignore',
				} );
			}
			// シフト投稿はスタッフ削除後に孤児として残るが、既存 spec
			// （nomination-booking.spec.ts 等）と同じ慣習で明示削除はしない。
			restoreProviderSettings();
		} );

		test( 'PR #316 / #440: 空き担当がある場合と全員貸切の場合の指名なし予約', async ( {
			page,
		} ) => {
			await test.step( '担当Aが貸切予約で埋まっていても、Bが空いていれば「指名なし」枠は選択可能で貸切指定チェックも有効になる（#440）', async () => {
				// @step 予約をすべて消し、スタッフ A にだけ翌月22日 10:00〜11:00 の貸切の予約を入れておく
				deleteAllBookings();
				// 担当Aにだけ、対象スロットの貸切予約を入れる（担当Bは空きのまま）。
				createBooking(
					menuId,
					staffAId,
					dateStr,
					SLOT_START,
					SLOT_END,
					1,
					true
				);
				wpCliArgs( [ 'transient', 'delete', '--all' ], {
					stdio: 'pipe',
				} );

				// @step そのメニューの予約画面を開き、スタッフは「指名なし」のまま、翌月へ送って22日を選ぶ
				await page.goto( `/booking/?menu_id=${ menuId }` );
				await page.waitForLoadState( 'networkidle' );
				await page.waitForSelector( '.vkbm-calendar', {
					state: 'visible',
					timeout: 15000,
				} );

				// 対象日は翌月のため「次の月」を1回送る。スタッフ選択欄には触れず
				// 「指名なし」（自動割当）のまま進める。
				await goToNextMonthLoaded( page );
				await page
					.locator( '.vkbm-calendar__day', {
						hasText: new RegExp( `^${ TARGET_DAY }$` ),
					} )
					.first()
					.click();

				// #440: 担当Aの貸切予約だけで枠全体が受付停止になっていた不具合の修正確認。
				// 担当Bが空いているため、この時間枠は選択可能なまま。
				// @check 10:00 の時間枠が選べる状態になっている
				const slot = page
					.locator( '.vkbm-slot-list__item' )
					.filter( { hasText: SLOT_START } )
					.first();
				await slot.waitFor( { state: 'visible', timeout: 15000 } );
				await expect( slot ).toBeEnabled();
				// @step 10:00 の時間枠を選ぶ
				await slot.click();

				// #440: 貸切チェックの無効化判定を booked_guests（全担当合計）ではなく
				// remaining（担当Bの空き）で行うよう修正したことの確認。
				// @check 「この時間帯を貸切にする」のチェックボックスが表示され、選べる状態になっている
				const checkbox = page.locator(
					'.vkbm-plan-summary__exclusive-checkbox'
				);
				await expect( checkbox ).toBeVisible();
				await expect( checkbox ).toBeEnabled();
			} );
			await test.step( '担当A・Bとも貸切予約で埋まっていれば「指名なし」ではその日が選べなくなる（回帰）', async () => {
				// @step 予約をすべて消し、スタッフ A・B の両方に翌月22日 10:00〜11:00 の貸切の予約を入れておく
				deleteAllBookings();
				// 担当A・Bの両方に、対象スロットの貸切予約を入れる（候補が全員貸切）。
				createBooking(
					menuId,
					staffAId,
					dateStr,
					SLOT_START,
					SLOT_END,
					1,
					true
				);
				createBooking(
					menuId,
					staffBId,
					dateStr,
					SLOT_START,
					SLOT_END,
					1,
					true
				);
				wpCliArgs( [ 'transient', 'delete', '--all' ], {
					stdio: 'pipe',
				} );

				// @step そのメニューの予約画面を開き、スタッフは「指名なし」のまま、翌月へ送る
				await page.goto( `/booking/?menu_id=${ menuId }` );
				await page.waitForLoadState( 'networkidle' );
				await page.waitForSelector( '.vkbm-calendar', {
					state: 'visible',
					timeout: 15000,
				} );

				// この spec 専用のシフトは対象日1日だけのため、月全体では
				// 「空き枠のある日」が0件になりうる。goToNextMonthLoaded の
				// available 件数待ちには依存せず、月送り→スピナー消滅だけを待つ。
				const metaResponse = page
					.waitForResponse(
						( res ) =>
							/calendar-meta/.test( res.url() ) &&
							res.status() === 200,
						{ timeout: 15000 }
					)
					.catch( () => null );
				await page.locator( '.vkbm-calendar__nav' ).last().click();
				await metaResponse;
				await page
					.locator( '.vkbm-calendar__spinner' )
					.waitFor( { state: 'detached', timeout: 15000 } )
					.catch( () => {
						// 既に detach 済み・未出現でも次のアサーションで判定する。
					} );

				// #440回帰確認: 候補の担当（A・B）が全員貸切のときだけ、指名を使うメニューの
				// 「指名なし」枠は受付停止になる（カレンダー日単位で disabled・--available 無し）。
				// @check カレンダーの22日が空きの表示にならず、選べない
				const targetDayButton = page
					.locator( '.vkbm-calendar__day', {
						hasText: new RegExp( `^${ TARGET_DAY }$` ),
					} )
					.first();
				await targetDayButton.waitFor( {
					state: 'visible',
					timeout: 15000,
				} );
				await expect( targetDayButton ).toBeDisabled();
				await expect( targetDayButton ).not.toHaveClass(
					/vkbm-calendar__day--available/
				);
			} );
		} );
	} );
} );
