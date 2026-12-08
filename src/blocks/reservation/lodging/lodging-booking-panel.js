import { __, _n, sprintf } from '@wordpress/i18n';
import {
	useCallback,
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	AvailabilityNotice,
	isLastBookingMonth,
	isFirstBookingMonth,
} from '../booking-ui/availability-notice';
import { joinSentences } from '../booking-ui/join-sentences';
import { GuestCountInput } from '../booking-ui/guest-count-input';
import { formatCurrency } from '../../shared/pricing';
import { formatGuestsCount } from '../../shared/guests';
import {
	buildBookingsViewUrl,
	resolveApiErrorMessage,
} from '../../shared/rest-error-message';
import { formatReservationDate } from '../date-format';
import { LodgingRangeCalendar } from './lodging-range-calendar';
import { LodgingRoomList } from './lodging-room-list';
import { NightRates, getNightPrice } from './night-rates';
import { ExtraGuestPriceNote } from '../components/extra-guest-fee-sentence';
import { buildPerRoomExtraGuestPriceNote } from '../pricing-breakdown';
import {
	CHECK_IN_TIME_STEP_MINUTES,
	addCheckInTimeOption,
	buildCheckInTimeOptions,
	hasLatestCheckInTime,
	isCheckInTimeInRange,
} from './check-in-time-options';
import {
	addDays,
	applyDateClick,
	countNights,
	getTodayIso,
	parseIsoDate,
	shiftMonth,
} from './stay-dates';
import {
	LODGING_CALENDAR_MAX_YEARS_AHEAD,
	getFetchableStartMonth,
} from '../booking-ui/service-period';
import './lodging.scss';

/**
 * 人数の入力値を、下限以上・上限以下の整数にそろえる。
 *
 * @param {unknown} value 入力値。
 * @param {number}  min   下限（1 以上）。
 * @param {number}  max   上限。
 * @return {number} min 以上 max 以下の整数。
 */
const clampGuests = ( value, min, max ) =>
	Math.min( Math.max( min, Math.floor( Number( value ) || min ) ), max );

/**
 * 選択中の表示の 1 行（見出し dt と値 dd）。
 *
 * 見出し列を固定幅にして、値の左端を行をまたいでそろえる（lodging.scss の .vkbm-lodging__summary-list）。
 *
 * @param {Object}  props
 * @param {string}  props.label 見出し。
 * @param {unknown} props.value 値。
 * @return {JSX.Element} 1 行（dt と dd）。
 */
const SummaryLine = ( { label, value } ) => (
	<>
		<dt className="vkbm-lodging__summary-label">{ label }</dt>
		<dd className="vkbm-lodging__summary-value">{ value }</dd>
	</>
);

/**
 * 日付と時刻を、それぞれ途中で折り返さない塊にして並べる。
 *
 * @param {string} date 日付の表示。
 * @param {string} time 時刻の表示。
 * @return {JSX.Element} 日付と時刻。
 */
const DateTimeValue = ( date, time ) => (
	<>
		<span className="text-nowrap">{ date }</span>{ ' ' }
		<span className="text-nowrap">{ time }</span>
	</>
);

/**
 * 宿泊プラン（泊単位のプラン）の予約画面。
 *
 * 流れは「宿泊人数 → カレンダーでチェックイン日・チェックアウト日 → 空いている客室 →
 * 選択中の表示 → 予約へ進む」。料金は人数で変わるため人数を先に入力する。
 * 空室と料金はサーバー（/vkbm/v1/lodging-availabilities）が計算した値をそのまま表示する。
 *
 * @param {Object}                          props
 * @param {number}                          props.menuId                  選択中のメニュー（泊単位のプラン）の ID。
 * @param {string}                          props.menuTitle               メニュー名。
 * @param {number[]}                        props.assignableRoomIds       プランを担当する客室 ID。
 * @param {Object}                          props.lodging                 メニューの REST フィールド vkbm_lodging（人数の上限・料金区分・料金の単位・時刻）。
 * @param {number}                          props.minGuests               最低申し込み人数（REST フィールド vkbm_nomination_min_guests。0 は制限なし）。
 * @param {?{year: number, month: number}}  props.servicePeriodStartMonth 提供期間の開始日が今日より先のときの開始日の年月（カレンダーの初期表示月に使う。なければ null）。
 * @param {string}                          props.siteToday               サイト時刻（WordPress のタイムゾーン）の今日（YYYY-MM-DD。カレンダーの上限年の基準。空文字ならブラウザの日付で代用する）。
 * @param {string}                          props.locale                  WordPress のロケール。
 * @param {string}                          props.guestsCountLabel        人数の見出し（業種プリセットの呼び方）。
 * @param {string}                          props.guestsUnitLabel         人数の単位。
 * @param {?string}                         props.currencySymbol          通貨記号。
 * @param {string}                          props.resourceLabelSingular   客室の呼び方。
 * @param {boolean}                         props.isEditor                ブロックエディターの中か。
 * @param {string}                          props.initialCheckIn          最初から選んでおくチェックイン日（YYYY-MM-DD。絞り込み検索で選んだ日程の引き継ぎ。空文字は引き継ぎなし）。
 * @param {string}                          props.initialCheckOut         最初から選んでおくチェックアウト日（YYYY-MM-DD。空文字は引き継ぎなし）。
 * @param {Object|null}                     props.restoredDraft           確認画面から戻ったときの所有者確認済み下書き。
 * @param {() => void}                      props.onDraftRestored         下書きの人数・客室を戻し終えたときに呼ぶ関数。
 * @param {boolean}                         props.isCarriedDatePast       URL で受け取った日程が過ぎていて引き継げなかったか（日程選択の直上で案内する）。
 * @param {(...args: unknown[]) => unknown} props.onSubmitDraft           下書きの内容を渡して保存・確認画面へ移動する関数（Promise を返す）。
 * @return {JSX.Element} 宿泊用の予約画面。
 */
const LodgingBookingPanel = ( {
	menuId,
	menuTitle,
	assignableRoomIds = [],
	lodging,
	minGuests = 0,
	servicePeriodStartMonth = null,
	siteToday = '',
	locale,
	guestsCountLabel,
	guestsUnitLabel,
	currencySymbol,
	resourceLabelSingular,
	isEditor,
	initialCheckIn = '',
	initialCheckOut = '',
	restoredDraft = null,
	onDraftRestored,
	isCarriedDatePast = false,
	onSubmitDraft,
} ) => {
	const idPrefix = useId();
	const guideId = `${ idPrefix }-guide`;
	const guestsHintId = `${ idPrefix }-guests-hint`;
	const actionHintId = `${ idPrefix }-action-hint`;
	const guestsLabelId = `${ idPrefix }-guests-label`;
	// 追加料金を使うプランで、全員の人数を入れることを伝える指示文の id（#1175）。
	const guestsInstructionId = `${ idPrefix }-guests-instruction`;
	const maxGuests = Math.max( 1, Number( lodging?.max_guests ) || 1 );
	// #1109: 人数欄の下限・初期値・説明文は、サーバーが受付で断る最低申し込み人数にそろえる。
	// 値の判定（1室1泊あたりは 0 など）は Availability_Service::get_menu_nomination_min_guests() だけで行い、ここでは再計算しない。
	const minGuestCount = Math.min(
		maxGuests,
		Math.max( 1, Math.floor( Number( minGuests ) || 0 ) )
	);
	const tiers = useMemo(
		() =>
			Array.isArray( lodging?.guest_tiers ) ? lodging.guest_tiers : [],
		[ lodging ]
	);
	const hasTiers = tiers.length > 0;
	// 1室1泊あたりで、規定人数を超えた分の追加料金を使うプランか。区分の金額は超過1名・1泊あたりの追加料金になる。
	const isExtraGuestFee = hasTiers && Boolean( lodging?.extra_guest_fee );
	const includedGuests = Math.max(
		1,
		Number( lodging?.included_guests ) || 1
	);
	const basePrice = Number( lodging?.base_price ) || 0;

	// 今日はブラウザの日付（サーバー側でも過去日・受付期間は検証される）。
	const [ todayIso ] = useState( () => getTodayIso() );
	// 取得できる月の上限年は、サーバーと同じサイト時刻の年から決める（ブラウザと年がずれる日にサーバーが拒否する月を取りに行かないため）。
	// siteToday の年が数値でないときは、ブラウザの日付の年で代用する。
	const siteYear = Number( String( siteToday ).slice( 0, 4 ) );
	const baseYear =
		Number.isFinite( siteYear ) && siteYear > 0
			? siteYear
			: Number( todayIso.slice( 0, 4 ) );
	const calendarMaxYear = baseYear + LODGING_CALENDAR_MAX_YEARS_AHEAD;
	// 絞り込み検索で選んだ日程の引き継ぎは、チェックイン日・チェックアウト日の両方がそろっているときだけ使う。
	const hasInitialRange = Boolean(
		parseIsoDate( initialCheckIn ) && parseIsoDate( initialCheckOut )
	);
	// 提供期間の開始月（effect の依存に使うため、数値に分けておく。なければ 0）。
	// 宿泊カレンダー API が取得できる範囲より先の開始月は、そこへ移動すると取得エラーになり次の月へも進めないため、開始月として使わない（範囲内の今月などを維持する）。
	const fetchableStartMonth = getFetchableStartMonth(
		servicePeriodStartMonth,
		calendarMaxYear
	);
	const servicePeriodStartYear = fetchableStartMonth?.year ?? 0;
	const servicePeriodStartMonthNumber = fetchableStartMonth?.month ?? 0;
	// 引き継いだ日程の月から表示する（引き継ぎが無ければ今月）。
	// 引き継ぎが無く、提供期間の開始日が先の日付のときは、開始日の月から表示する。
	const [ monthCursor, setMonthCursor ] = useState( () => {
		if ( ! hasInitialRange && fetchableStartMonth ) {
			return {
				year: fetchableStartMonth.year,
				month: fetchableStartMonth.month,
			};
		}
		const start = parseIsoDate(
			hasInitialRange ? initialCheckIn : getTodayIso()
		);
		return { year: start.year, month: start.month };
	} );
	const [ range, setRange ] = useState( () =>
		hasInitialRange
			? { checkIn: initialCheckIn, checkOut: initialCheckOut }
			: { checkIn: '', checkOut: '' }
	);
	// 引き継いだ日程が、このプランで選べるか確かめ終わるまで覚えておく（利用者が日程を触ったら捨てる）。
	const carriedRangeRef = useRef( hasInitialRange ? { ...range } : null );
	// 引き継げなかった日程の案内。kind は 'past'（過ぎていた）か 'unavailable'（選べなかった）、range は選べなかった日程。
	// 利用者が日程を選び直したら消す。
	const [ carryNotice, setCarryNotice ] = useState(
		isCarriedDatePast ? { kind: 'past', range: null } : null
	);
	// 入力中は空文字も許す。範囲への丸めは欄を離れた時に行う。
	const [ guestsInput, setGuestsInput ] = useState( () =>
		String( minGuestCount )
	);
	const guests = Math.floor( Number( guestsInput ) ) || 0;
	// 料金区分があるときは、最初の区分に下限の人数を入れておく（合計が下限未満で始まらないようにする）。
	const [ tierCounts, setTierCounts ] = useState( () =>
		tiers.map( ( _, index ) => ( index === 0 ? minGuestCount : 0 ) )
	);
	const [ availability, setAvailability ] = useState( {
		status: 'idle',
		data: null,
		error: '',
	} );
	const [ calendarAvailability, setCalendarAvailability ] = useState( {
		status: 'loading',
		days: [],
	} );
	const [ checkoutAvailability, setCheckoutAvailability ] = useState( {
		status: 'idle',
		days: [],
		maxNights: 30,
	} );
	const [ unavailableNotice, setUnavailableNotice ] = useState( null );
	const [ isUnavailableNoticePending, setIsUnavailableNoticePending ] =
		useState( false );
	const unavailableNoticeNonceRef = useRef( 0 );
	const unavailableNoticeFrameRef = useRef( null );
	const [ availabilityRetry, setAvailabilityRetry ] = useState( 0 );
	const [ selectedRoomId, setSelectedRoomId ] = useState( 0 );
	// 確認画面から戻ったときの復元は、人数と客室をそれぞれ1回だけ行う。
	const restoredInputsRef = useRef( false );
	const restoredRoomRef = useRef( false );
	// 復元した人数（客室の復元は、この人数で問い合わせた空室結果だけを使う）。null は人数を問わない。
	const restoredGuestCountRef = useRef( null );
	const [ isRoomLost, setIsRoomLost ] = useState( false );
	const [ isSubmitting, setIsSubmitting ] = useState( false );
	const [ submitError, setSubmitError ] = useState( '' );
	const requestIdRef = useRef( 0 );
	const previousPriceAvailabilityRef = useRef( null );
	// 客室を選ぶ前の通知で、同じ日程の再取得（人数の変更）か、日程を選んだ直後の初回かを見分ける。
	const lastDoneStayKeyRef = useRef( null );
	const [ priceStatusText, setPriceStatusText ] = useState( '' );
	const [ pendingPriceAnnouncement, setPendingPriceAnnouncement ] =
		useState( null );
	const priceAnnouncementTimerRef = useRef( null );
	const cancelPriceAnnouncement = useCallback( () => {
		clearTimeout( priceAnnouncementTimerRef.current );
		priceAnnouncementTimerRef.current = null;
		setPendingPriceAnnouncement( null );
		setPriceStatusText( '' );
	}, [] );

	const guestCount = hasTiers
		? tierCounts.reduce( ( total, count ) => total + count, 0 )
		: guests;
	const isGuestCountValid =
		guestCount >= minGuestCount && guestCount <= maxGuests;
	const tierCountsKey = tierCounts.join( ',' );
	const isRangeComplete = Boolean( range.checkIn && range.checkOut );
	const nights = countNights( range.checkIn, range.checkOut );
	const isSingleRoomPlan = assignableRoomIds.length === 1;
	// effect が再取得を始める前の描画でも、前の日程・人数の結果を確定に使わない。
	const availabilityKey = JSON.stringify( [
		menuId,
		range.checkIn,
		range.checkOut,
		guestCount,
		hasTiers ? tierCountsKey : null,
	] );
	const isCurrentAvailability =
		availability.status === 'done' &&
		availability.requestKey === availabilityKey &&
		isRangeComplete &&
		isGuestCountValid;

	// 表示月の1泊の空き状況は、チェックアウト選択中も月送りに合わせて問い合わせる。
	useEffect( () => {
		let active = true;
		setCalendarAvailability( ( current ) => ( {
			...current,
			status: 'loading',
		} ) );
		apiFetch( {
			path: addQueryArgs( '/vkbm/v1/lodging-calendar-meta', {
				menu_id: menuId,
				year: monthCursor.year,
				month: monthCursor.month,
			} ),
		} )
			.then( ( response ) => {
				if ( active ) {
					setCalendarAvailability( {
						status: 'done',
						days: response?.days ?? [],
						bookingRange: response?.booking_range,
					} );
				}
			} )
			.catch( ( error ) => {
				if ( active ) {
					setCalendarAvailability( ( current ) => ( {
						...current,
						status: 'error',
						busy: error?.code === 'rate_limited',
						days: [],
					} ) );
				}
			} );
		return () => {
			active = false;
		};
	}, [ menuId, monthCursor.year, monthCursor.month, availabilityRetry ] );

	// チェックイン日が決まったときだけ、滞在全体のチェックアウト候補を問い合わせる。
	useEffect( () => {
		if ( ! range.checkIn || range.checkOut ) {
			setCheckoutAvailability( {
				status: 'idle',
				days: [],
				maxNights: 30,
			} );
			return undefined;
		}
		let active = true;
		setCheckoutAvailability( ( current ) => ( {
			...current,
			status: 'loading',
			days: [],
			maxNights: current.maxNights,
		} ) );
		apiFetch( {
			path: addQueryArgs( '/vkbm/v1/lodging-calendar-meta', {
				menu_id: menuId,
				year: Number( range.checkIn.slice( 0, 4 ) ),
				month: Number( range.checkIn.slice( 5, 7 ) ),
				check_in_date: range.checkIn,
			} ),
		} )
			.then( ( response ) => {
				if ( active ) {
					setCheckoutAvailability( {
						status: 'done',
						days: response?.days ?? [],
						bookingRange: response?.booking_range,
						maxNights: Number( response?.max_nights ) || 30,
					} );
				}
			} )
			.catch( ( error ) => {
				if ( active ) {
					setCheckoutAvailability( ( current ) => ( {
						...current,
						status: 'error',
						busy: error?.code === 'rate_limited',
						days: [],
					} ) );
				}
			} );
		return () => {
			active = false;
		};
	}, [ menuId, range.checkIn, range.checkOut, availabilityRetry ] );

	// 日程・人数が変わったら、前の通知予約を取り消して空室を問い合わせ直す。
	useEffect( () => {
		cancelPriceAnnouncement();
		if ( ! isRangeComplete || ! isGuestCountValid ) {
			requestIdRef.current += 1;
			// 日程を空にした／人数が範囲外になったら、次に同じ日程を選び直したときは初回として扱う。
			lastDoneStayKeyRef.current = null;
			setAvailability( { status: 'idle', data: null, error: '' } );
			return;
		}

		requestIdRef.current += 1;
		const requestId = requestIdRef.current;
		// 同じ日程の再取得（人数の変更）の間は、直前の結果を残して泊ごとの料金の表を出したままにする
		// （表が外れて再マウントされると、画面の高さが跳ね、開いた <details> も閉じる）。日程が変わったときは捨てる。
		const stayKey = `${ range.checkIn }|${ range.checkOut }`;
		setAvailability( ( current ) => ( {
			...current,
			status: 'loading',
			data: current.stayKey === stayKey ? current.data : null,
			error: '',
			stayKey,
		} ) );

		apiFetch( {
			path: addQueryArgs( '/vkbm/v1/lodging-availabilities', {
				menu_id: menuId,
				check_in_date: range.checkIn,
				check_out_date: range.checkOut,
				guests: guestCount,
				guest_tiers: hasTiers ? tierCounts : undefined,
			} ),
		} )
			.then( ( response ) => {
				// 古い問い合わせの結果は捨てる（日程を変えた直後に前の結果が出るのを防ぐ）。
				if ( requestId !== requestIdRef.current ) {
					return;
				}
				setAvailability( {
					status: 'done',
					data: response,
					error: '',
					stayKey,
					requestKey: availabilityKey,
				} );
			} )
			.catch( ( error ) => {
				if ( requestId !== requestIdRef.current ) {
					return;
				}
				setAvailability( {
					status: 'error',
					busy: error?.code === 'rate_limited',
					data: null,
					error: resolveApiErrorMessage(
						error,
						__(
							'Failed to read free space.',
							'vk-booking-manager'
						),
						false
					),
				} );
			} );
		return () => {
			requestIdRef.current += 1;
		};
		// tierCounts は内容が同じ間は再取得しないよう、文字列化した tierCountsKey で見る。
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		cancelPriceAnnouncement,
		availabilityKey,
		menuId,
		range.checkIn,
		range.checkOut,
		guestCount,
		tierCountsKey,
		isRangeComplete,
		isGuestCountValid,
		hasTiers,
		availabilityRetry,
	] );

	const availabilityBusy =
		calendarAvailability.busy ||
		checkoutAvailability.busy ||
		availability.busy;
	// 日程確定後もチェックアウト側の上限を使い、翌月で操作できるようにする。
	const bookingRange = range.checkIn
		? {
				first_date: addDays( range.checkIn, 1 ),
				last_date: addDays(
					range.checkIn,
					checkoutAvailability.maxNights || 30
				),
		  }
		: calendarAvailability.bookingRange;

	const rooms = useMemo( () => {
		if (
			! isCurrentAvailability ||
			! Array.isArray( availability.data?.rooms )
		) {
			return [];
		}
		return isSingleRoomPlan
			? availability.data.rooms.filter(
					( room ) => room.id === assignableRoomIds[ 0 ]
			  )
			: availability.data.rooms;
	}, [
		availability,
		isCurrentAvailability,
		isSingleRoomPlan,
		assignableRoomIds,
	] );
	// 表示・ボタン・下書き送信は、同じ問い合わせ結果から導いた客室を使う。
	const selectedRoom = rooms.find(
		( room ) =>
			room.id ===
			( isSingleRoomPlan ? assignableRoomIds[ 0 ] : selectedRoomId )
	);
	// 予約者区分または休前日・特定日の料金があるプランで、泊ごとの内訳を出す（サーバーが判定する）。
	// 同じ日程の再取得中（status が loading で直前の結果が残っている間）も、表は出したままにする。
	const isRateTiersEnabled =
		( availability.status === 'done' ||
			( availability.status === 'loading' &&
				availability.data !== null ) ) &&
		availability.data?.rate_tiers_enabled === true;
	// 通知の effect の依存に入れるため、同じ取得結果の間は同じ配列を返す。
	const nightRates = useMemo(
		() =>
			isRateTiersEnabled ? availability.data?.night_rates ?? [] : [],
		[ isRateTiersEnabled, availability ]
	);
	const checkInTime =
		availability.data?.check_in_time || lodging?.check_in_time || '';
	// 最終チェックイン時刻は空文字（未設定）も有効な値のため、|| ではなく ?? でたどる。
	const latestCheckInTime =
		availability.data?.latest_check_in_time ??
		lodging?.latest_check_in_time ??
		'';
	const checkOutTime =
		availability.data?.check_out_time || lodging?.check_out_time || '';
	const [ estimatedCheckInTime, setEstimatedCheckInTime ] = useState( null );
	// 到着予定時刻を選ばずに進もうとしたときに、欄の直下へエラーを出す。
	const [ isCheckInTimeMissing, setIsCheckInTimeMissing ] = useState( false );
	// 下書きの人数を復元してから、同じ条件で空室を問い合わせる。別のプランの下書きは使わない。
	useEffect( () => {
		if (
			! restoredDraft ||
			restoredInputsRef.current ||
			Number( restoredDraft.menu_id ) !== menuId
		) {
			return;
		}
		restoredInputsRef.current = true;
		const restoredGuests = Math.max(
			1,
			Math.floor( Number( restoredDraft.guests ) ) || 1
		);
		setGuestsInput( String( restoredGuests ) );
		restoredGuestCountRef.current = hasTiers ? null : restoredGuests;
		// 予約者区分の構成が下書きと同じときだけ、区分ごとの人数を戻す。
		if (
			hasTiers &&
			Array.isArray( restoredDraft.guest_tiers ) &&
			restoredDraft.guest_tiers.length === tiers.length
		) {
			const restoredCounts = restoredDraft.guest_tiers.map(
				( tier ) => Number( tier?.count ) || 0
			);
			setTierCounts( restoredCounts );
			restoredGuestCountRef.current = restoredCounts.reduce(
				( total, count ) => total + count,
				0
			);
		}
		setEstimatedCheckInTime(
			restoredDraft.lodging?.estimated_check_in_time || null
		);
	}, [ restoredDraft, menuId, hasTiers, tiers ] );
	// 今も選べる客室だけを、復元した人数で問い合わせた空室応答から戻す。
	useEffect( () => {
		if (
			! restoredDraft ||
			! restoredInputsRef.current ||
			restoredRoomRef.current ||
			! isCurrentAvailability
		) {
			return;
		}
		const expectedGuestCount = restoredGuestCountRef.current;
		if (
			expectedGuestCount !== null &&
			guestCount !== expectedGuestCount
		) {
			return;
		}
		restoredRoomRef.current = true;
		const restoredRoomId = Number( restoredDraft.resource_id ) || 0;
		const room = rooms.find( ( item ) => item.id === restoredRoomId );
		if ( room ) {
			setSelectedRoomId( room.id );
		} else if ( restoredRoomId > 0 && ! isSingleRoomPlan && rooms.length ) {
			// 選んでいた客室が埋まっていたことを、客室一覧の上の案内で一度だけ伝える。
			// 空室が1件も無いときは、引き継いだ日程の案内（carryNotice）が出る。
			setIsRoomLost( true );
		}
		if ( onDraftRestored ) {
			onDraftRestored();
		}
	}, [
		restoredDraft,
		isCurrentAvailability,
		rooms,
		guestCount,
		isSingleRoomPlan,
		onDraftRestored,
	] );
	const estimatedCheckInTimeRef = useRef( null );
	// 選んだ時刻（下書きから戻した時刻を含む）は、今の受付時間の範囲内のときだけ使う。範囲外なら未選択に戻す。
	const selectedEstimatedCheckInTime =
		estimatedCheckInTime &&
		isCheckInTimeInRange(
			estimatedCheckInTime,
			checkInTime,
			latestCheckInTime
		)
			? estimatedCheckInTime
			: '';
	// 範囲内でも区切りでない時刻（この変更の前に作られた下書きの 16:45 など）は、選択肢に加えて残す。
	const checkInTimeOptions = useMemo(
		() =>
			addCheckInTimeOption(
				buildCheckInTimeOptions(
					checkInTime,
					latestCheckInTime,
					CHECK_IN_TIME_STEP_MINUTES
				),
				selectedEstimatedCheckInTime
			),
		[ checkInTime, latestCheckInTime, selectedEstimatedCheckInTime ]
	);
	// プランが変わったときだけ到着予定時刻を戻す。表示直後（確認画面から戻した時刻を含む）には消さない。
	const checkInTimeMenuIdRef = useRef( menuId );
	useEffect( () => {
		if ( checkInTimeMenuIdRef.current === menuId ) {
			return;
		}
		checkInTimeMenuIdRef.current = menuId;
		setEstimatedCheckInTime( null );
		setIsCheckInTimeMissing( false );
	}, [ menuId ] );

	// 即時応答ではloadingの描画が省略されるため、描画状態の遷移ではなく新しい取得結果を判定する。
	// 初回取得・客室選択では通知せず、再取得成功時（客室選択済みならその客室、未選択なら泊ごとの料金）だけ短い合計を知らせる。
	useEffect( () => {
		const isNewResult =
			previousPriceAvailabilityRef.current !== availability;
		previousPriceAvailabilityRef.current = availability;
		cancelPriceAnnouncement();
		if ( isCurrentAvailability && isNewResult ) {
			// 客室を選んでいるときはその客室の合計、選ぶ前は泊ごとの料金（nightRates）の合計を知らせる。
			// 客室を選ぶ前は、同じ日程で取得し直したとき（人数の変更）だけ知らせ、日程を選んだ直後の初回は知らせない。
			const stayKey = `${ range.checkIn }|${ range.checkOut }`;
			const isRefetchForSameStay = lastDoneStayKeyRef.current === stayKey;
			lastDoneStayKeyRef.current = stayKey;
			const nightPrices = nightRates.map( getNightPrice );
			let total = null;
			if (
				selectedRoom &&
				( ! isSingleRoomPlan || isRefetchForSameStay )
			) {
				total = selectedRoom.total_price;
			} else if (
				isRefetchForSameStay &&
				nightPrices.length > 0 &&
				nightPrices.every( ( price ) => price !== null )
			) {
				total = nightPrices.reduce( ( sum, price ) => sum + price, 0 );
			}
			if ( total !== null ) {
				setPendingPriceAnnouncement( {
					requestId: requestIdRef.current,
					text: sprintf(
						/* translators: 1: 更新後の泊数、2: 更新後の宿泊合計金額。 */
						_n(
							'Price updated: %1$d night, total %2$s.',
							'Price updated: %1$d nights, total %2$s.',
							nights,
							'vk-booking-manager'
						),
						nights,
						formatCurrency( total, currencySymbol )
					),
				} );
			}
		}
	}, [
		availability,
		isCurrentAvailability,
		isSingleRoomPlan,
		selectedRoom,
		nightRates,
		range.checkIn,
		range.checkOut,
		nights,
		currencySymbol,
		cancelPriceAnnouncement,
	] );

	// 空の通知領域がコミットされた後のeffectで予約し、同額の即時応答でもDOMを更新する。
	useEffect( () => {
		if ( ! pendingPriceAnnouncement ) {
			return;
		}
		priceAnnouncementTimerRef.current = setTimeout( () => {
			if ( pendingPriceAnnouncement.requestId === requestIdRef.current ) {
				setPriceStatusText( pendingPriceAnnouncement.text );
			}
			priceAnnouncementTimerRef.current = null;
		}, 100 );
		return () => {
			clearTimeout( priceAnnouncementTimerRef.current );
		};
	}, [ pendingPriceAnnouncement ] );

	// 引き継いだ日程がこのプランで選べないとき（受付期間・締切の外、または空室なし）は、別の日へ差し替えず空に戻す。
	// 空室が届いて選べると分かったら、引き継ぎの確認は終わり。
	useEffect( () => {
		const carried = carriedRangeRef.current;
		if ( ! carried || availability.busy ) {
			return;
		}

		if (
			range.checkIn !== carried.checkIn ||
			range.checkOut !== carried.checkOut
		) {
			carriedRangeRef.current = null;
			return;
		}

		if (
			availability.status === 'error' ||
			( isCurrentAvailability && rooms.length === 0 )
		) {
			carriedRangeRef.current = null;
			setSelectedRoomId( 0 );
			setIsRoomLost( false );
			setRange( { checkIn: '', checkOut: '' } );
			setCarryNotice( { kind: 'unavailable', range: carried } );
			// 提供期間の開始日が先のとき、表示月が開始月より前に残らないよう開始月へ移す（開始月以降の表示月は維持する）。
			if ( servicePeriodStartYear && servicePeriodStartMonthNumber ) {
				setMonthCursor( ( current ) =>
					current.year * 12 + current.month <
					servicePeriodStartYear * 12 + servicePeriodStartMonthNumber
						? {
								year: servicePeriodStartYear,
								month: servicePeriodStartMonthNumber,
						  }
						: current
				);
			}
		} else if ( isCurrentAvailability ) {
			carriedRangeRef.current = null;
		}
	}, [
		availability.status,
		availability.busy,
		isCurrentAvailability,
		rooms,
		range,
		servicePeriodStartYear,
		servicePeriodStartMonthNumber,
	] );

	// 結果が届いたとき、選んでいた客室が無ければ選択を外して知らせる（読み込み中は外さない）。
	useEffect( () => {
		if (
			isCurrentAvailability &&
			! isSingleRoomPlan &&
			selectedRoomId &&
			! selectedRoom
		) {
			setSelectedRoomId( 0 );
			setIsRoomLost( true );
		}
	}, [
		isCurrentAvailability,
		isSingleRoomPlan,
		selectedRoomId,
		selectedRoom,
	] );

	useEffect( () => {
		setSubmitError( '' );
	}, [ range, selectedRoomId, guestCount ] );

	// 同じ案内も live region の中身を空から入れ直して読み上げられるよう、予約済みの更新を管理する。
	const cancelUnavailableNoticeFrame = useCallback( () => {
		const scheduled = unavailableNoticeFrameRef.current;
		if ( ! scheduled ) {
			return;
		}
		if ( scheduled.type === 'animation-frame' ) {
			window.cancelAnimationFrame( scheduled.id );
		} else {
			window.clearTimeout( scheduled.id );
		}
		unavailableNoticeFrameRef.current = null;
	}, [] );

	useEffect(
		() => () => {
			cancelUnavailableNoticeFrame();
		},
		[ cancelUnavailableNoticeFrame ]
	);

	const handleSelectDate = useCallback(
		( iso ) => {
			carriedRangeRef.current = null;
			// 利用者が日程を選び直したら、確認画面から戻ったときの客室の復元は打ち切る。
			restoredRoomRef.current = true;
			cancelUnavailableNoticeFrame();
			setCarryNotice( null );
			setSelectedRoomId( 0 );
			setIsRoomLost( false );
			setUnavailableNotice( null );
			setIsUnavailableNoticePending( false );
			setRange( ( current ) => applyDateClick( current, iso ) );
		},
		[ cancelUnavailableNoticeFrame ]
	);

	const handleUnavailableDate = useCallback(
		( iso ) => {
			setCarryNotice( null );
			const firstBlocked = checkoutAvailability.days.find(
				( day ) => ! day.available
			)?.date;
			// チェックアウト用の理由は、チェックイン済みでチェックアウト未選択のときだけ使う。
			const isChoosingCheckOut = Boolean(
				range.checkIn && ! range.checkOut
			);
			const isStayBlocked = Boolean(
				isChoosingCheckOut && firstBlocked && iso >= firstBlocked
			);
			const isBeyondMaxNights = Boolean(
				isChoosingCheckOut &&
					iso >
						addDays( range.checkIn, checkoutAvailability.maxNights )
			);
			const message = isBeyondMaxNights
				? sprintf(
						/* translators: %s: unavailable check-out date. */
						__(
							'%s cannot be selected as the check-out date because it exceeds the maximum number of nights.',
							'vk-booking-manager'
						),
						formatReservationDate( iso, locale )
				  )
				: isStayBlocked
				? sprintf(
						/* translators: %s: unavailable check-out date. */
						__(
							'%s cannot be selected as the check-out date because the stay includes an unavailable night.',
							'vk-booking-manager'
						),
						formatReservationDate( iso, locale )
				  )
				: sprintf(
						/* translators: %s: unavailable date. */
						__(
							'%s is not available. Please choose another date.',
							'vk-booking-manager'
						),
						formatReservationDate( iso, locale )
				  );
			cancelUnavailableNoticeFrame();
			setUnavailableNotice( null );
			setIsUnavailableNoticePending( true );
			const showNotice = () => {
				unavailableNoticeFrameRef.current = null;
				unavailableNoticeNonceRef.current += 1;
				setIsUnavailableNoticePending( false );
				setUnavailableNotice( {
					message,
					nonce: unavailableNoticeNonceRef.current,
				} );
			};
			if ( typeof window.requestAnimationFrame === 'function' ) {
				unavailableNoticeFrameRef.current = {
					type: 'animation-frame',
					id: window.requestAnimationFrame( showNotice ),
				};
			} else {
				unavailableNoticeFrameRef.current = {
					type: 'timeout',
					id: window.setTimeout( showNotice, 0 ),
				};
			}
		},
		[
			cancelUnavailableNoticeFrame,
			checkoutAvailability.days,
			checkoutAvailability.maxNights,
			locale,
			range.checkIn,
			range.checkOut,
		]
	);

	const handleSelectRoom = useCallback( ( roomId ) => {
		setIsRoomLost( false );
		setSelectedRoomId( roomId );
	}, [] );

	const handleResetRange = () => {
		carriedRangeRef.current = null;
		restoredRoomRef.current = true;
		cancelUnavailableNoticeFrame();
		setCarryNotice( null );
		setSelectedRoomId( 0 );
		setIsRoomLost( false );
		setUnavailableNotice( null );
		setIsUnavailableNoticePending( false );
		setRange( { checkIn: '', checkOut: '' } );
	};

	// 今月より前へは動かさない。
	const isCurrentMonth = useMemo( () => {
		const today = parseIsoDate( todayIso );
		return (
			monthCursor.year * 12 + monthCursor.month <=
			today.year * 12 + today.month
		);
	}, [ todayIso, monthCursor ] );
	const isFirstMonth =
		isCurrentMonth ||
		isFirstBookingMonth( calendarAvailability.bookingRange, monthCursor );

	// サイト時刻の今年 + 2 年の 12 月より先へは動かさない（空き状況の窓口が 400 を返すため。下限の「今月より前」はブラウザの日付基準）。
	// 窓口の範囲は PHP の Availability_Service::get_lodging_calendar_meta() と同じ値で、2 か所にある。
	const isLastMonth = useMemo(
		() =>
			( monthCursor.year >= calendarMaxYear &&
				monthCursor.month >= 12 ) ||
			isLastBookingMonth( bookingRange, monthCursor ),
		[ calendarMaxYear, monthCursor, bookingRange ]
	);

	const handleMonthChange = useCallback(
		( delta ) => {
			const today = parseIsoDate( todayIso );
			const next = shiftMonth( monthCursor, delta );
			const nextMonthKey = `${ next.year }-${ String(
				next.month
			).padStart( 2, '0' ) }`;
			if (
				( delta > 0 &&
					bookingRange?.last_date &&
					nextMonthKey > bookingRange.last_date.slice( 0, 7 ) ) ||
				( delta < 0 &&
					calendarAvailability.bookingRange?.first_date &&
					nextMonthKey <
						calendarAvailability.bookingRange.first_date.slice(
							0,
							7
						) )
			) {
				return;
			}
			if (
				next.year * 12 + next.month < today.year * 12 + today.month ||
				next.year > calendarMaxYear
			) {
				return;
			}
			// 子の effect が応答前に操作元を解除しないよう、月と同時に更新する。
			setCalendarAvailability( ( value ) => ( {
				...value,
				status: 'loading',
			} ) );
			setMonthCursor( next );
		},
		[
			monthCursor,
			todayIso,
			calendarMaxYear,
			bookingRange,
			calendarAvailability.bookingRange,
		]
	);

	const handleProceed = () => {
		if ( isEditor ) {
			setSubmitError(
				__(
					'The editor does not transition to the confirmation page.',
					'vk-booking-manager'
				)
			);
			return;
		}
		if ( ! selectedRoom || ! isRangeComplete ) {
			return;
		}

		// 到着予定時刻は選択が必須。未選択なら欄の直下にエラーを出し、欄へ移動する。
		if ( ! selectedEstimatedCheckInTime ) {
			setIsCheckInTimeMissing( true );
			estimatedCheckInTimeRef.current?.focus();
			return;
		}

		setIsSubmitting( true );
		setSubmitError( '' );

		// 金額・泊数・チェックイン／チェックアウトの日時はサーバーが計算し直すため、送るのは選んだ内容だけ。
		onSubmitDraft( {
			menu_id: menuId,
			resource_id: selectedRoom.id,
			menu_label: menuTitle,
			staff_label: selectedRoom.name,
			is_staff_preferred: false,
			check_in_date: range.checkIn,
			check_out_date: range.checkOut,
			estimated_check_in_time: selectedEstimatedCheckInTime,
			guests: guestCount,
			...( hasTiers ? { guest_tiers: tierCounts } : {} ),
		} ).catch( ( error ) => {
			setSubmitError(
				resolveApiErrorMessage(
					error,
					__(
						'Failed to save reservation details. Please try again later.',
						'vk-booking-manager'
					),
					false,
					buildBookingsViewUrl()
				)
			);
			setIsSubmitting( false );
		} );
	};

	// 日程が決まり、空いている客室があるのにまだ選んでいないとき、ガイド行で次の操作（客室を選ぶ）を伝える。
	// 空室の確認中や満室・取得失敗のときは、選べる客室が無いので促さない。
	const shouldPromptRoomSelection =
		isRangeComplete &&
		! selectedRoom &&
		availability.status === 'done' &&
		rooms.length > 0;

	// カレンダーの下のガイド行（今の状態と次にすることを伝える）。
	let guideText = isUnavailableNoticePending
		? ''
		: __( 'Select the check-in date.', 'vk-booking-manager' );
	if ( unavailableNotice ) {
		guideText = unavailableNotice.message;
	} else if ( range.checkIn && ! range.checkOut ) {
		const firstUnavailable = checkoutAvailability.days.find(
			( day ) => ! day.available
		)?.date;
		const maxCheckout = firstUnavailable
			? addDays( firstUnavailable, -1 )
			: checkoutAvailability.days.at( -1 )?.date;
		if ( checkoutAvailability.status !== 'done' || ! maxCheckout ) {
			guideText = sprintf(
				/* translators: %s: check-in date. */
				__(
					'Check-in: %s. Next, select the check-out date.',
					'vk-booking-manager'
				),
				formatReservationDate( range.checkIn, locale )
			);
		} else if ( maxCheckout <= range.checkIn ) {
			guideText = __(
				'No stay is available from this check-in date. Please choose another date.',
				'vk-booking-manager'
			);
		} else {
			guideText = sprintf(
				/* translators: 1: check-in date, 2: latest check-out date. */
				__(
					'Check-in: %1$s. Next, select the check-out date (up to %2$s).',
					'vk-booking-manager'
				),
				formatReservationDate( range.checkIn, locale ),
				maxCheckout ? formatReservationDate( maxCheckout, locale ) : ''
			);
		}
	} else if ( shouldPromptRoomSelection ) {
		guideText = sprintf(
			/* translators: 1: check-in date, 2: check-out date, 3: label for a room (e.g. room). */
			__(
				'Check-in: %1$s, check-out: %2$s. Next, select an available %3$s from the list. Select a date to choose again.',
				'vk-booking-manager'
			),
			formatReservationDate( range.checkIn, locale ),
			formatReservationDate( range.checkOut, locale ),
			resourceLabelSingular
		);
	} else if ( isRangeComplete ) {
		guideText = sprintf(
			/* translators: 1: check-in date, 2: check-out date. */
			__(
				'Check-in: %1$s, check-out: %2$s. Select a date to choose again.',
				'vk-booking-manager'
			),
			formatReservationDate( range.checkIn, locale ),
			formatReservationDate( range.checkOut, locale )
		);
	}

	// 画面の読み上げ用に、空室の問い合わせ結果を知らせる文（見た目には出さない）。
	let roomsStatusText = '';
	if ( availability.status === 'loading' ) {
		roomsStatusText = __(
			'Checking available rooms…',
			'vk-booking-manager'
		);
	} else if ( isCurrentAvailability && isSingleRoomPlan && selectedRoom ) {
		roomsStatusText = sprintf(
			/* translators: %s: 確定した客室名。 */
			__(
				'%s is available; you can proceed to reservation.',
				'vk-booking-manager'
			),
			selectedRoom.name
		);
	} else if ( isCurrentAvailability ) {
		roomsStatusText = sprintf(
			/* translators: %d: number of available rooms. */
			_n(
				'%d room is available.',
				'%d rooms are available.',
				rooms.length,
				'vk-booking-manager'
			),
			rooms.length
		);
	}

	const renderGuestsInput = () => {
		if ( maxGuests < 2 ) {
			return null;
		}

		const hint = (
			<p className="vkbm-plan-summary__hint" id={ guestsHintId }>
				{ sprintf(
					/* translators: 1: minimum number of guests with unit (e.g. 1), 2: maximum number of guests with unit (e.g. 4). */
					__(
						'The number of guests can be from %1$s to %2$s.',
						'vk-booking-manager'
					),
					formatGuestsCount( minGuestCount, guestsUnitLabel ),
					formatGuestsCount( maxGuests, guestsUnitLabel )
				) }
			</p>
		);

		if ( hasTiers ) {
			return (
				<div
					className="vkbm-plan-summary__guest-tiers"
					role="group"
					aria-labelledby={ guestsLabelId }
					aria-describedby={
						isExtraGuestFee
							? `${ guestsInstructionId } ${ guestsHintId }`
							: guestsHintId
					}
				>
					<span
						className="vkbm-plan-summary__guests-label"
						id={ guestsLabelId }
					>
						{ guestsCountLabel }
					</span>
					{ /* 追加料金を使うプランは、追加の人数ではなく全員の人数を入れることを入力欄の前で伝える（#1175）。 */ }
					{ isExtraGuestFee && (
						<p
							className="vkbm-plan-summary__hint vkbm-plan-summary__guests-instruction"
							id={ guestsInstructionId }
						>
							{ __(
								'Enter the number of all guests staying for each category.',
								'vk-booking-manager'
							) }
						</p>
					) }
					{ tiers.map( ( tier, index ) => (
						<div
							key={ `${ index }-${ tier.label }` }
							className="vkbm-plan-summary__guest-tier"
						>
							<label
								className="vkbm-plan-summary__guest-tier-label"
								htmlFor={ `${ idPrefix }-tier-${ index }` }
							>
								<span className="text-nowrap">
									{ tier.label }
								</span>
							</label>
							<GuestCountInput
								id={ `${ idPrefix }-tier-${ index }` }
								className="vkbm-plan-summary__guests-select"
								min="0"
								max={ maxGuests }
								step="1"
								value={ tierCounts[ index ] ?? 0 }
								onChange={ ( event ) => {
									const value = Math.max(
										0,
										Math.floor(
											Number( event.target.value ) || 0
										)
									);
									setTierCounts( ( current ) =>
										current.map( ( count, i ) =>
											i === index ? value : count
										)
									);
								} }
							/>
						</div>
					) ) }
					{ hint }
					{ guestCount > maxGuests && (
						<p className="vkbm-plan-summary__hint vkbm-plan-summary__hint--warning">
							{ sprintf(
								/* translators: %s: maximum number of guests with unit (e.g. 4). */
								__(
									'The number of guests can be up to %s.',
									'vk-booking-manager'
								),
								formatGuestsCount( maxGuests, guestsUnitLabel )
							) }
						</p>
					) }
					{ guestCount < 1 && (
						<p className="vkbm-plan-summary__hint vkbm-plan-summary__hint--warning">
							{ __(
								'Please select at least one guest.',
								'vk-booking-manager'
							) }
						</p>
					) }
					{ guestCount >= 1 && guestCount < minGuestCount && (
						<p className="vkbm-plan-summary__hint vkbm-plan-summary__hint--warning">
							{ sprintf(
								/* translators: %d: minimum number of guests required to book this menu. */
								__(
									'Please set the number of guests to %d or more.',
									'vk-booking-manager'
								),
								minGuestCount
							) }
						</p>
					) }
				</div>
			);
		}

		return (
			<div className="vkbm-plan-summary__guests">
				<label
					className="vkbm-plan-summary__guests-label"
					htmlFor={ `${ idPrefix }-guests` }
				>
					{ guestsCountLabel }
				</label>
				<GuestCountInput
					id={ `${ idPrefix }-guests` }
					className="vkbm-plan-summary__guests-select"
					min={ minGuestCount }
					max={ maxGuests }
					step="1"
					value={ guestsInput }
					aria-describedby={ guestsHintId }
					onChange={ ( event ) =>
						setGuestsInput( event.target.value )
					}
					onBlur={ () =>
						setGuestsInput(
							String(
								clampGuests(
									guestsInput,
									minGuestCount,
									maxGuests
								)
							)
						)
					}
				/>
				{ hint }
			</div>
		);
	};

	// 料金の単位の補足。1名1泊あたりの区分のあるメニューは区分ごとの単価が人数欄に出ているため出さない。
	// 追加料金を使う1室1泊あたりは、基本料金に含まれる人数と、超えた分に追加料金がかかることを案内する。
	// 日によって料金が変わるプランは、最安の金額を「〜」付きにして、日付と客室を選ぶと泊ごとの料金が出ることを添える。
	const renderPriceUnitNote = () => {
		const hasVariableRate = Boolean( lodging?.has_variable_rate );
		// 平日が0円でも、休前日・特定日に金額があればカードは「¥0〜」を出すため、補足も出す。
		if (
			( hasTiers && ! isExtraGuestFee ) ||
			( ! isExtraGuestFee && basePrice <= 0 && ! hasVariableRate )
		) {
			return null;
		}

		const lowestPrice = Number( lodging?.lowest_price ?? NaN );
		const formattedPrice = formatCurrency(
			hasVariableRate && Number.isFinite( lowestPrice )
				? lowestPrice
				: basePrice,
			currencySymbol
		);
		const price = hasVariableRate
			? sprintf(
					/* translators: %s: the lowest price (e.g. ¥7,000). The price differs by day, so it is shown as "from". */
					__( '%s~', 'vk-booking-manager' ),
					formattedPrice
			  )
			: formattedPrice;
		let text;
		if ( isExtraGuestFee ) {
			// 人数欄には追加料金を出さないため、区分ごとの追加料金（平日の金額）をここに並べる（#1175）。
			text = (
				<ExtraGuestPriceNote
					note={ buildPerRoomExtraGuestPriceNote( {
						priceText: price,
						includedGuestsText: formatGuestsCount(
							includedGuests,
							guestsUnitLabel
						),
						tiers,
						currencySymbol,
					} ) }
				/>
			);
		} else {
			text =
				lodging?.price_unit === 'per_room'
					? sprintf(
							/* translators: %s: plan price per room per night. */
							__(
								'The rate is %s per room per night. It does not change with the number of guests.',
								'vk-booking-manager'
							),
							price
					  )
					: sprintf(
							/* translators: %s: plan price per guest per night. */
							__(
								'The rate is %s per guest per night.',
								'vk-booking-manager'
							),
							price
					  );
		}

		if ( ! hasVariableRate ) {
			return <p className="vkbm-plan-summary__hint">{ text }</p>;
		}

		return (
			<p className="vkbm-plan-summary__hint">
				{ text }{ ' ' }
				{ __(
					'However, the rate varies by day, such as pre-holidays and special dates.',
					'vk-booking-manager'
				) }{ ' ' }
				{ isSingleRoomPlan
					? __(
							'Select your dates to see the rate for each night.',
							'vk-booking-manager'
					  )
					: __(
							'Select your dates and a room to see the rate for each night.',
							'vk-booking-manager'
					  ) }
			</p>
		);
	};

	const renderCarryNotice = () => {
		if ( ! carryNotice ) {
			return null;
		}

		let message;
		if ( carryNotice.kind === 'past' ) {
			message = joinSentences(
				__(
					'The dates you had selected have passed.',
					'vk-booking-manager'
				),
				__( 'Please select your dates again.', 'vk-booking-manager' )
			);
		} else {
			const carriedNights = countNights(
				carryNotice.range.checkIn,
				carryNotice.range.checkOut
			);
			message = joinSentences(
				sprintf(
					/* translators: 1: check-in date, 2: number of nights. */
					__(
						'The dates you selected (%1$s, %2$s) cannot be booked for this plan because no rooms are available or they are outside the booking period.',
						'vk-booking-manager'
					),
					formatReservationDate( carryNotice.range.checkIn, locale ),
					sprintf(
						/* translators: %d: number of nights. */
						_n(
							'%d night',
							'%d nights',
							carriedNights,
							'vk-booking-manager'
						),
						carriedNights
					)
				),
				__( 'Please select your dates again.', 'vk-booking-manager' )
			);
		}

		return (
			<p className="vkbm-alert vkbm-alert__warning vkbm-alert--compact">
				{ message }
			</p>
		);
	};

	return (
		<div className="vkbm-lodging">
			{ renderGuestsInput() }
			{ renderPriceUnitNote() }

			{ /* 引き継いだ日程で予約できなかったことの案内。領域は常設し、中身だけを入れ替える（フォーカスは移さない）。 */ }
			<div className="vkbm-lodging__carry-notice" role="status">
				{ renderCarryNotice() }
			</div>

			<AvailabilityNotice
				busy={ availabilityBusy }
				outside={
					! range.checkIn &&
					calendarAvailability.bookingRange?.in_range === false
				}
				range={ calendarAvailability.bookingRange }
				cursor={ monthCursor }
				loading={
					calendarAvailability.status === 'loading' ||
					checkoutAvailability.status === 'loading' ||
					availability.status === 'loading'
				}
				lastMonth={
					! range.checkIn &&
					isLastBookingMonth( bookingRange, monthCursor )
				}
				onRetry={ () => setAvailabilityRetry( ( value ) => value + 1 ) }
			/>
			<LodgingRangeCalendar
				year={ monthCursor.year }
				month={ monthCursor.month }
				range={ range }
				todayIso={ todayIso }
				onSelectDate={ handleSelectDate }
				isInteractionDisabled={
					availabilityBusy ||
					( ! range.checkIn &&
						calendarAvailability.bookingRange?.in_range === false )
				}
				onUnavailableDate={ handleUnavailableDate }
				isLoading={ calendarAvailability.status === 'loading' }
				onMonthChange={ handleMonthChange }
				isPrevDisabled={ isFirstMonth }
				isNextDisabled={ isLastMonth }
				guideId={ guideId }
				locale={ locale }
				availability={
					availabilityBusy
						? { status: 'loading', days: [] }
						: calendarAvailability
				}
				checkoutAvailability={
					availabilityBusy
						? { status: 'loading', days: [] }
						: checkoutAvailability
				}
				maxNights={ checkoutAvailability.maxNights }
			/>
			{ /* 凡例。今の段階で使う空き状況（チェックアウト日を選ぶ段階では候補の空き状況も）を読み込めなかったときはエラーの案内に替え、
			     それ以外は今の段階の ○ / × の意味を出す。 */ }
			{ ( calendarAvailability.status === 'error' ||
				( range.checkIn &&
					! range.checkOut &&
					checkoutAvailability.status === 'error' ) ) &&
			! availabilityBusy ? (
				<p className="vkbm-lodging__availability-legend">
					{ sprintf(
						/* translators: %s: label for a room (e.g. room). */
						__(
							'Could not load availability. Select your dates to check whether a %s is available.',
							'vk-booking-manager'
						),
						resourceLabelSingular
					) }
				</p>
			) : (
				<ul className="vkbm-lodging__availability-legend">
					{ range.checkIn && ! range.checkOut ? (
						<>
							<li>
								{ __(
									'○ : Available as check-out date',
									'vk-booking-manager'
								) }
							</li>
							<li>
								{ __(
									'× : Not available for check-in (fully booked, etc.)',
									'vk-booking-manager'
								) }
							</li>
						</>
					) : (
						<>
							<li>
								{ __(
									'○ : Available for check-in',
									'vk-booking-manager'
								) }
							</li>
							<li>
								{ joinSentences(
									__(
										'× : Not available for check-in (fully booked, etc.).',
										'vk-booking-manager'
									),
									__(
										'If it can be your check-out date, it changes to ○ after you select a check-in date.',
										'vk-booking-manager'
									)
								) }
							</li>
						</>
					) }
				</ul>
			) }

			<div className="vkbm-lodging__guide-row">
				<p id={ guideId } className="vkbm-lodging__guide" role="status">
					{ guideText }
				</p>
				{ range.checkIn && (
					<button
						type="button"
						className="vkbm-button vkbm-button__sm vkbm-button-outline vkbm-button-outline__primary"
						onClick={ handleResetRange }
					>
						{ __( 'Reselect dates', 'vk-booking-manager' ) }
					</button>
				) }
			</div>

			{ /* 結果の件数・読み込み中・選べなくなった客室の読み上げ。領域は常設し、中身だけを入れ替える。
			     選べなくなった客室の見た目の案内は、客室一覧と同じまとまりに見えるよう一覧の見出しの直下に出す。 */ }
			<div role="status" className="vkbm-lodging__live">
				<span className="vkbm-lodging__sr-only">
					{ roomsStatusText }
				</span>
				{ ! isSingleRoomPlan && isRoomLost && (
					<span className="vkbm-lodging__sr-only">
						{ __(
							'The room you selected is no longer available. Please select again.',
							'vk-booking-manager'
						) }
					</span>
				) }
			</div>

			<div
				role="status"
				aria-atomic="true"
				className="vkbm-lodging__sr-only vkbm-lodging__price-status"
			>
				{ priceStatusText }
			</div>

			{ isRangeComplete && isRateTiersEnabled && (
				<NightRates
					nights={ nightRates }
					locale={ locale }
					currencySymbol={ currencySymbol }
					guestsUnitLabel={ guestsUnitLabel }
				/>
			) }

			{ isRangeComplete &&
				! availabilityBusy &&
				! ( isSingleRoomPlan && selectedRoom ) && (
					<LodgingRoomList
						status={
							availability.status === 'done' &&
							! isCurrentAvailability
								? 'loading'
								: availability.status
						}
						hideHeading={ isSingleRoomPlan }
						isRoomLost={ ! isSingleRoomPlan && isRoomLost }
						rooms={ rooms }
						error={ availability.error }
						nights={ nights }
						currencySymbol={ currencySymbol }
						selectedRoomId={ selectedRoomId }
						onSelectRoom={ handleSelectRoom }
						isGuestCountValid={ isGuestCountValid }
					/>
				) }

			<div className="vkbm-lodging__summary-container">
				<div className="vkbm-plan-summary__status vkbm-plan-summary__status--detached vkbm-lodging__summary">
					<div className="vkbm-lodging__summary-body">
						<div className="vkbm-lodging__summary-column vkbm-lodging__summary-column--stay">
							{ isRangeComplete ? (
								<>
									<dl className="vkbm-lodging__summary-list">
										<SummaryLine
											label={ __(
												'Check-in',
												'vk-booking-manager'
											) }
											value={ DateTimeValue(
												formatReservationDate(
													range.checkIn,
													locale
												),
												checkInTime
											) }
										/>
										<SummaryLine
											label={ __(
												'Check-out',
												'vk-booking-manager'
											) }
											value={ DateTimeValue(
												formatReservationDate(
													range.checkOut,
													locale
												),
												checkOutTime
											) }
										/>
										<SummaryLine
											label={ __(
												'Number of nights',
												'vk-booking-manager'
											) }
											value={ sprintf(
												/* translators: %d: number of nights. */
												_n(
													'%d night',
													'%d nights',
													nights,
													'vk-booking-manager'
												),
												nights
											) }
										/>
									</dl>
									<dl className="vkbm-lodging__summary-list">
										<SummaryLine
											label={ resourceLabelSingular }
											value={
												selectedRoom ? (
													selectedRoom.name
												) : (
													<span className="vkbm-lodging__summary-placeholder">
														{ isSingleRoomPlan
															? '—'
															: __(
																	'Not selected',
																	'vk-booking-manager'
															  ) }
													</span>
												)
											}
										/>
										<SummaryLine
											label={ guestsCountLabel }
											value={ formatGuestsCount(
												guestCount,
												guestsUnitLabel
											) }
										/>
									</dl>
								</>
							) : (
								<p className="vkbm-lodging__summary-empty">
									{ __(
										'Not selected',
										'vk-booking-manager'
									) }
								</p>
							) }
						</div>
						{ selectedRoom && (
							<div className="vkbm-lodging__summary-column vkbm-lodging__summary-column--price">
								<dl className="vkbm-lodging__summary-list vkbm-lodging__summary-list--total">
									<SummaryLine
										label={ sprintf(
											/* translators: %d: 泊数。 */
											_n(
												'Total for %d night',
												'Total for %d nights',
												nights,
												'vk-booking-manager'
											),
											nights
										) }
										value={ formatCurrency(
											selectedRoom.total_price,
											currencySymbol
										) }
									/>
								</dl>
							</div>
						) }
					</div>
					<div className="vkbm-plan-summary__field">
						<label
							className="vkbm-plan-summary__label text-nowrap"
							htmlFor={ `${ idPrefix }-check-in-time` }
						>
							{ __(
								'Estimated check-in time',
								'vk-booking-manager'
							) }
						</label>
						<select
							ref={ estimatedCheckInTimeRef }
							id={ `${ idPrefix }-check-in-time` }
							required
							value={ selectedEstimatedCheckInTime }
							onChange={ ( event ) => {
								setEstimatedCheckInTime(
									event.target.value || null
								);
								// 時刻を選んだらエラーを外す（「選択してください」へ戻したときはそのまま）。
								if ( event.target.value ) {
									setIsCheckInTimeMissing( false );
								}
							} }
							aria-invalid={
								isCheckInTimeMissing ? 'true' : undefined
							}
							aria-describedby={
								isCheckInTimeMissing
									? `${ idPrefix }-check-in-time-error ${ idPrefix }-check-in-time-hint`
									: `${ idPrefix }-check-in-time-hint`
							}
						>
							<option value="">
								{ __( 'Please select', 'vk-booking-manager' ) }
							</option>
							{ checkInTimeOptions.map( ( time ) => (
								<option key={ time } value={ time }>
									{ time }
								</option>
							) ) }
						</select>
						{ isCheckInTimeMissing && (
							<p
								id={ `${ idPrefix }-check-in-time-error` }
								className="vkbm-plan-summary__date-error"
								role="alert"
							>
								{ __(
									'Please select your estimated check-in time.',
									'vk-booking-manager'
								) }
							</p>
						) }
						<p
							className="vkbm-plan-summary__hint"
							id={ `${ idPrefix }-check-in-time-hint` }
						>
							{ hasLatestCheckInTime(
								checkInTime,
								latestCheckInTime
							)
								? sprintf(
										/* translators: 1: プランのチェックイン時刻（HH:MM）。 2: プランの最終チェックイン時刻（HH:MM）。 */
										__(
											'Please choose a time between %1$s and %2$s.',
											'vk-booking-manager'
										),
										checkInTime,
										latestCheckInTime
								  )
								: sprintf(
										/* translators: %s: プランのチェックイン時刻（HH:MM）。 */
										__(
											'Please choose a time at or after %s.',
											'vk-booking-manager'
										),
										checkInTime
								  ) }
						</p>
					</div>
					<div className="vkbm-plan-summary__actions">
						{ ! isSingleRoomPlan && ! selectedRoom && (
							<p
								id={ actionHintId }
								className="vkbm-plan-summary__hint vkbm-lodging__action-hint"
							>
								{ sprintf(
									/* translators: %s: label for a room (e.g. room). */
									__(
										'Select a %s to proceed to reservation.',
										'vk-booking-manager'
									),
									resourceLabelSingular
								) }
							</p>
						) }
						<button
							type="button"
							className="vkbm-plan-summary__action vkbm-button vkbm-button__md vkbm-button__primary"
							onClick={ handleProceed }
							disabled={
								availabilityBusy ||
								! selectedRoom ||
								isSubmitting
							}
							aria-describedby={
								isSingleRoomPlan || selectedRoom
									? undefined
									: actionHintId
							}
						>
							{ isSubmitting
								? __( 'Processing…', 'vk-booking-manager' )
								: __(
										'Proceed to Reservation',
										'vk-booking-manager'
								  ) }
						</button>
						{ submitError && (
							<p className="vkbm-plan-summary__error">
								{ submitError }
							</p>
						) }
					</div>
				</div>
			</div>
		</div>
	);
};

export default LodgingBookingPanel;
