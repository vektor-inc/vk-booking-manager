import { MyTickets } from './components/my-tickets';
import { ticketMenuUrl } from './ticket-navigation';
import {
	useTicketStatus,
	TicketStatus,
	TicketSummary,
	TicketLoginPrompt,
} from './components/ticket-status';
import { TicketMemberPicker } from './components/ticket-member-picker';
import { __, sprintf } from '@wordpress/i18n';
import {
	lazy,
	Suspense,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { formatCurrency, normalizePriceValue } from '../shared/pricing';
import { formatBookingDateTimeParts } from './format-wp-date';
import { hasProviderPhoneNumber } from './provider-phone';
import { resolveLoginState } from '../shared/auth';
import { resolveApiErrorMessage } from '../shared/rest-error-message';
import {
	isBookingTimeConflict,
	isDraftUnavailable,
	normalizeBookingError,
	notifyBookingFailed,
	parseJsonWithFallback,
} from './booking-confirm-error';
import { isLodgingReservation } from '../shared/reservation-config';
import { sanitizeDraftToken } from '../shared/draft-token';
import { formatGuestsCount } from '../shared/guests';
import { BookingSummaryItems } from './components/booking-summary-items';
import {
	getMenuHeading,
	readMenuLabelsFromConfig,
	resolveMenuLabels,
} from './components/menu-label';
import {
	BookingStayDatetime,
	isStayBooking,
} from './components/booking-stay-datetime';
import {
	buildExtraGuestFeeRows,
	buildGuestCompositionText,
	buildPriceTierRows,
	buildServiceBasicFeeRow,
	calculateBaseFeeTotal,
	isMultiGuestFlatPricing,
	sumPriceTierSubtotals,
} from './pricing-breakdown';
import {
	getBrandLogoAlt,
	ReservationHeader,
} from './components/reservation-header';
import { ReservationFooter } from './components/reservation-footer';
import {
	buildFooterModel,
	extractFooterSettings,
} from './components/footer-model';
import { PricingRowLabel } from './components/pricing-row-label';
import { BookingCompleteNotice } from './components/booking-complete-notice';
import {
	GuestBackButton,
	GuestContactFields,
	GuestLoginPrompt,
} from './components/guest-contact-fields';
import { useCustomerAddress } from './hooks/use-customer-address';
import {
	CustomerAddressField,
	validateCustomerAddress,
} from './components/customer-address-field';
import { GuestVerificationSent } from './components/guest-verification-sent';
import {
	BOOKING_CUSTOMER_MODE,
	buildGuestBookingPayload,
	hasGuestContactErrors,
	normalizeBookingCustomerMode,
	postGuestBooking,
	readGuestAuthSettings,
	validateGuestContact,
} from './guest-booking';
import { AttendeeSelector } from './components/attendee-selector';
import { RequiredLabelText } from './components/required-label-text';
import BookingCustomFields, {
	buildCustomFieldsPayload,
	filterCustomFieldDefinitions,
	normalizeCustomFieldDefinitions,
	normalizeCustomFieldValues,
	validateCustomFieldValues,
} from './components/booking-custom-fields';
import { useAttendeeOptions, useAttendeeSelection } from './attendee-selection';
import {
	buildDatetimeReselectUrl,
	buildReservationStartUrl,
	clearConfirmFields,
	filterCommonConfirmFields,
	loadConfirmFields,
	saveConfirmFields,
} from './draft-reselect';

// 予約時の入力項目の検証エラー（サーバーの Booking_Custom_Fields::create_error() と揃える）。
const CUSTOM_FIELD_INVALID_CODE = 'vkbm_custom_field_invalid';

// 宿泊予約の確認画面のサマリは別チャンクに分け、宿泊の予約を確認するときだけ読み込む。
const LodgingConfirmSummary = lazy( () =>
	import(
		/* webpackChunkName: "lodging-confirm-summary" */ './lodging/lodging-confirm-summary'
	)
);

const getQueryParam = ( key ) => {
	if ( typeof window === 'undefined' ) {
		return '';
	}
	const params = new URLSearchParams( window.location.search );
	const value = params.get( key ) || '';
	return key === 'draft' ? sanitizeDraftToken( value ) : value;
};

const parseQueryParams = () => {
	if ( typeof window === 'undefined' ) {
		return {};
	}

	try {
		const params = new URLSearchParams( window.location.search );
		return {
			auth: params.get( 'vkbm_auth' ) || '',
			draft: sanitizeDraftToken( params.get( 'draft' ) || '' ),
		};
	} catch ( error ) {
		return {};
	}
};

const buildApiPath = ( base, query = {} ) => {
	const params = new URLSearchParams();
	Object.entries( query ).forEach( ( [ key, value ] ) => {
		if ( value !== undefined && value !== null && value !== '' ) {
			params.append( key, value );
		}
	} );
	return `${ base }?${ params.toString() }`;
};

const buildLogoutFallbackUrl = () => {
	if ( typeof window === 'undefined' ) {
		return '/wp-login.php?action=logout';
	}
	const redirect = encodeURIComponent( window.location.href );
	return `/wp-login.php?action=logout&redirect_to=${ redirect }`;
};

const SummaryRow = ( { label, value, valueClassName } ) => (
	<dl className="vkbm-confirm__summary-item">
		<dt className="vkbm-confirm__summary-item-title">{ label }</dt>
		<dd
			className={ [ 'vkbm-confirm__summary-item-value', valueClassName ]
				.filter( Boolean )
				.join( ' ' ) }
		>
			{ value || '—' }
		</dd>
	</dl>
);

export const BookingConfirmApp = ( {
	redirectUrl,
	termsLabel,
	policyText,
	successMessage,
	reservationPageUrl = '',
	isEditor = false,
	// issue #512: サーバー側（render_block フィルタ）が同一リクエスト内で判明した
	// ログイン失敗コードを wrapper の data-vkbm-login-error に埋め込み、view.js 経由で
	// ここまで渡す。初回の auth-form 取得時だけ REST の login_error パラメータとして送る。
	initialLoginError = '',
	// issue #512 植草指摘（ちらつき対策）: 上記コードに対応する、サーバー側フォール
	// バックが既に表示していたエラー文そのもの。REST 応答が届くまでの間、同じ文言を
	// 表示し続けるための初期値として使う。
	initialLoginErrorMessage = '',
	// issue #516: サーバー側（render_block フィルタ）が同一リクエスト内で発行した
	// 会員登録失敗トークンを wrapper の data-vkbm-registration-error-key に埋め込み、
	// view.js → app.js 経由でここまで渡す。初回の auth-form 取得時だけ REST の
	// registration_error_key パラメータとして送る。トークン自体に個人情報は含まれない。
	initialRegistrationErrorKey = '',
} ) => {
	const userBootstrap = useMemo( () => {
		if ( typeof window === 'undefined' ) {
			return null;
		}
		return window.vkbmCurrentUserBootstrap || null;
	}, [] );
	const draftToken = useMemo( () => getQueryParam( 'draft' ), [] );
	// 日時を選び直す前に退避した入力値。下書きのメニューと照合してから、最初の取得で1回だけ戻す。
	const [ savedFields, setSavedFields ] = useState( null );
	const savedFieldsStateRef = useRef( 'pending' );
	const menuChangedRestoreRef = useRef( false );
	const [ draft, setDraft ] = useState( null );
	const [ menu, setMenu ] = useState( null );
	// #391: このメニューで指名機能を使うか。サーバ（Booking_Draft_Controller::get_draft）が
	// メニュー単位の判定結果を authoritative な値として返すため、フロント側でメニューメタから
	// 再計算せずそのまま使う（改竄防止・二重実装防止）。draft 読込前は既定で true として扱う
	// （読込前に指名料行等を一瞬非表示にするちらつきを避けるため。既存の staff_enabled 判定と同じ方針）。
	const nominationEnabledForMenu = draft?.nomination_enabled !== false;
	const [ staff, setStaff ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState( '' );
	const [ loadErrorCode, setLoadErrorCode ] = useState( '' );
	const [ memo, setMemo ] = useState( '' );
	const [ attendeeName, setAttendeeName ] = useState( '' );
	const [ attendeeNameMode, setAttendeeNameMode ] = useState( 'disabled' );
	const [ attendeeNameLabel, setAttendeeNameLabel ] = useState(
		__( 'Name of the person receiving the service', 'vk-booking-manager' )
	);
	const [ attendeeNameError, setAttendeeNameError ] = useState( '' );
	const [ attendeeNotFoundRefresh, setAttendeeNotFoundRefresh ] =
		useState( false );
	// 予約時の入力項目（#1147）の定義・入力値・項目ごとのエラー。
	const [ customFieldDefinitions, setCustomFieldDefinitions ] = useState(
		[]
	);
	const applicableCustomFieldDefinitions = filterCustomFieldDefinitions(
		customFieldDefinitions,
		draft?.menu_id
	);
	const [ customFieldValues, setCustomFieldValues ] = useState( {} );
	const [ customFieldErrors, setCustomFieldErrors ] = useState( {} );
	useEffect( () => {
		if (
			! menuChangedRestoreRef.current ||
			! customFieldDefinitions.length
		) {
			return;
		}
		menuChangedRestoreRef.current = false;
		setCustomFieldValues( ( values ) =>
			filterCommonConfirmFields( values, customFieldDefinitions )
		);
	}, [ customFieldDefinitions, savedFields ] );
	// フォーカスを移す入力項目の ID。描画が終わってから移す（定義を取り直した直後は、まだ欄が無いため）。
	const [ customFieldFocusRequest, setCustomFieldFocusRequest ] =
		useState( null );
	const attendeeNameRef = useRef( null );
	const [ agreeCancellationPolicy, setAgreeCancellationPolicy ] =
		useState( false );
	const [ agreeTermsOfService, setAgreeTermsOfService ] = useState( false );
	const [ submitting, setSubmitting ] = useState( false );
	const [ ticketSubmitFailure, setTicketSubmitFailure ] = useState( null );
	const [ submitError, setSubmitError ] = useState( '' );
	const [ attendeeSubmitFallback, setAttendeeSubmitFallback ] =
		useState( '' );
	const [ success, setSuccess ] = useState( false );
	const [ consumedTicket, setConsumedTicket ] = useState( null );
	// お気に入り（いつもの）登録の状態。確認画面のチェックボックスで希望を受け取り、
	// 予約確定後に登録する。
	const [ favoriteOptIn, setFavoriteOptIn ] = useState( false );
	const [ favoriteSaved, setFavoriteSaved ] = useState( false );
	const [ favoriteError, setFavoriteError ] = useState( '' );
	const [ createdStatus, setCreatedStatus ] = useState( '' );
	const [ customerName, setCustomerName ] = useState( '' );
	const [ customerNameError, setCustomerNameError ] = useState( '' );
	const customerNameRef = useRef( null );
	const [ customerNameFocusRequest, setCustomerNameFocusRequest ] =
		useState( 0 );
	const [ customerPhone, setCustomerPhone ] = useState( '' );
	const [ ticketMember, setTicketMember ] = useState( null );
	const [ currentUser, setCurrentUser ] = useState( null );
	const currentUserRequest = useRef( null );
	const {
		address: customerAddress,
		setAddress: setCustomerAddress,
		isEdited: isCustomerAddressEdited,
	} = useCustomerAddress( {
		enabled:
			resolveLoginState( { userBootstrap, isEditor } ) &&
			Boolean( draft?.lodging ),
		isProxy: Boolean( currentUser?.can_manage_reservations ),
		currentUser,
	} );
	const addressRef = useRef( null );
	const [ addressError, setAddressError ] = useState( '' );
	const [ addressRequired, setAddressRequired ] = useState( true );
	const [ phoneRequired, setPhoneRequired ] = useState( true );

	// 保存住所の自動入力でも、解消した入力エラーを取り除く。
	useEffect( () => {
		if (
			addressError &&
			! validateCustomerAddress( customerAddress, addressRequired )
		) {
			setAddressError( '' );
		}
	}, [ customerAddress, addressRequired, addressError ] );

	const [ providerNote, setProviderNote ] = useState( '' );
	const [ paymentMethod, setPaymentMethod ] = useState( 'onsite' );
	const [ canManageReservations, setCanManageReservations ] = useState(
		Boolean( userBootstrap?.canManageReservations )
	);
	const [ logoutUrl, setLogoutUrl ] = useState(
		userBootstrap?.logoutUrl || ''
	);
	const [ shiftDashboardUrl, setShiftDashboardUrl ] = useState(
		userBootstrap?.shiftDashboardUrl || ''
	);
	const [ settingsUrl, setSettingsUrl ] = useState(
		userBootstrap?.settingsUrl || ''
	);
	const [ providerCancellationPolicy, setProviderCancellationPolicy ] =
		useState( '' );
	const [ providerTermsOfService, setProviderTermsOfService ] =
		useState( '' );
	const [ providerPaymentMethod, setProviderPaymentMethod ] = useState( '' );
	// 仮予約の完了画面で見出しの下に出す案内文（REST の実効値。空のままなら標準文を使う）。
	const [ pendingCompleteMessage, setPendingCompleteMessage ] =
		useState( '' );
	const [
		guestEmailVerificationRequired,
		setGuestEmailVerificationRequired,
	] = useState( true );
	const [ providerName, setProviderName ] = useState( '' );
	// 予約画面と同じフッター（#796）。キャンセルポリシー・利用規約の本文は上の state と同じ値。
	const [ footerSettings, setFooterSettings ] = useState( null );
	const providerPhone =
		window.vkbmReservationConfig?.providerPhone?.trim() || '';
	const [ providerLogoUrl, setProviderLogoUrl ] = useState( '' );
	const [ providerLogoWidth, setProviderLogoWidth ] = useState( 0 );
	const [ showProviderLogo, setShowProviderLogo ] = useState( false );
	const [ showProviderName, setShowProviderName ] = useState( false );
	const [ resourceLabelSingular, setResourceLabelSingular ] = useState(
		__( 'Staff', 'vk-booking-manager' )
	);
	const [ noNominationLabel, setNoNominationLabel ] = useState(
		__( 'No preference', 'vk-booking-manager' )
	);
	const [ nominationFeeLabel, setNominationFeeLabel ] = useState(
		__( 'Nomination fee', 'vk-booking-manager' )
	);
	const [ otherConditionsLabel, setOtherConditionsLabel ] = useState(
		__( 'Other conditions', 'vk-booking-manager' )
	);
	// 数量の見出し（複数人一括予約）。REST が実効値を返す。
	const [ guestsCountLabel, setGuestsCountLabel ] = useState(
		__( 'Number of guests', 'vk-booking-manager' )
	);
	// 数量の単位。REST が実効値（null はロケール既定に解決済み）を返す。空文字は単位なし。
	const [ guestsUnitLabel, setGuestsUnitLabel ] = useState( '' );
	// 確認画面は下書き REST が解決したメニューの表記を使う。
	const menuGuestsCountLabel =
		draft?.menu_guests_count_label ?? guestsCountLabel;
	const menuGuestsUnitLabel =
		draft?.menu_guests_unit_label ?? guestsUnitLabel;
	// メニューの呼び方（既定のままなら空文字）。REST を待たずに最初の描画から出すため、ページに埋め込まれた値を初期値にする。
	const [ menuLabel, setMenuLabel ] = useState(
		() => readMenuLabelsFromConfig().menuLabel
	);
	const [ resolvedReservationPageUrl, setResolvedReservationPageUrl ] =
		useState( reservationPageUrl || '' );
	const [ taxLabelText, setTaxLabelText ] = useState( '' );
	const [ currencySymbol, setCurrencySymbol ] = useState( '' );
	// 予約の受付方法（基本設定）。読み込みが終わるまでは「会員のみ」（今までの画面）として扱う。
	const [ bookingCustomerMode, setBookingCustomerMode ] = useState(
		BOOKING_CUSTOMER_MODE.MEMBER
	);
	// 基本設定の読み込みが終わったか（成功・失敗を問わない）。未ログインのお客様に、受付方法が決まる前の画面を一瞬見せないために使う。
	const [ providerSettingsSettled, setProviderSettingsSettled ] =
		useState( false );

	const isLoggedIn = resolveLoginState( { userBootstrap, isEditor } );
	// 名簿から「ご利用になる方」を選ぶ機能。無効、または取得できない場合は従来の名前の入力欄にする。
	const {
		options: attendeeOptions,
		selectionOptions: attendeeSelectionOptions,
		lookupKey: attendeeLookupKey,
		loading: attendeeLoading,
		stale: attendeeStale,
		refreshing: attendeeRefreshing,
		refetch: refetchAttendeeOptions,
	} = useAttendeeOptions( {
		enabled: isLoggedIn && Boolean( draft ),
		isProxy: canManageReservations,
		customerPhone,
		startAt: draft?.slot?.start_at || '',
		endAt: draft?.slot?.end_at || '',
		guests: Math.max( 1, Math.floor( Number( draft?.guests ) || 1 ) ),
		isLodging: Boolean( draft?.lodging ),
	} );
	const attendeeRosterActive = attendeeOptions?.enabled === true;
	const attendee = useAttendeeSelection( {
		options: attendeeSelectionOptions,
		isProxy: canManageReservations,
		scope: attendeeLookupKey,
		restored: savedFields?.attendee,
	} );

	const queryDefaults = useMemo( () => parseQueryParams(), [] );
	const [ authMode, setAuthMode ] = useState( queryDefaults.auth || '' );
	const [ authFormHtml, setAuthFormHtml ] = useState( '' );
	const [ authLoading, setAuthLoading ] = useState( false );
	// issue #512 植草指摘（ちらつき対策）: 初期値をサーバー側フォールバックの
	// エラー文で埋めておく。REST 応答が届くまでの間、空にせず表示し続ける。
	const [ authError, setAuthError ] = useState( initialLoginErrorMessage );
	// issue #512: 初回の auth-form 取得だけ initialLoginError を送るためのフラグ。
	const initialLoginErrorSentRef = useRef( false );
	// issue #516: 初回の auth-form 取得だけ initialRegistrationErrorKey を送るためのフラグ。
	const initialRegistrationErrorSentRef = useRef( false );
	// authFormHtml（dangerouslySetInnerHTML）の描画先。エラー要素への
	// フォーカス（下記 useEffect）に使う。
	const authFormContainerRef = useRef( null );
	// 予約完了ブロックのコンテナ。完了時にフォーカスを移すために使う。
	const completeNoticeRef = useRef( null );
	const [ bookingsLoading, setBookingsLoading ] = useState( false );
	const [ bookingsError, setBookingsError ] = useState( '' );
	const [ bookings, setBookings ] = useState( [] );
	const [ cancellingBookingId, setCancellingBookingId ] = useState( 0 );
	// 会員登録せずに予約するお客様の入力。ログイン・新規登録の欄へ切り替えても消さない（親のこの state が持つ）。
	const [ guestContact, setGuestContact ] = useState( {
		name: '',
		email: '',
		phone: '',
	} );
	const [ guestErrors, setGuestErrors ] = useState( {
		name: '',
		email: '',
		phone: '',
	} );
	const [ guestHoneypot, setGuestHoneypot ] = useState( '' );
	// 確認メールを送ったあとの画面の内容（送り前は null）。
	const [ guestSent, setGuestSent ] = useState( null );
	const guestNameRef = useRef( null );
	const guestEmailRef = useRef( null );
	const guestPhoneRef = useRef( null );
	const guestSentRef = useRef( null );
	const [ guestEmailFocusRequest, setGuestEmailFocusRequest ] = useState( 0 );
	// 「どちらでも」で入力欄を切り替えたあとに、切り替え先の最初の入力欄へフォーカスを移すための要求。
	const [ guestNameFocusRequest, setGuestNameFocusRequest ] = useState( 0 );
	const [ authFocusPending, setAuthFocusPending ] = useState( false );
	const timezone = draft?.meta?.timezone || '';

	const pricingSummary = useMemo( () => {
		const taxIncluded = Boolean( draft?.menu_price_tax_included );
		const taxLabel = taxLabelText.trim() !== '' ? taxLabelText : '';
		const ensureTaxLabel = ( label ) =>
			taxIncluded && taxLabel ? `${ label }${ taxLabel }` : label;

		const basePrice =
			normalizePriceValue( draft?.menu_price ) ??
			normalizePriceValue( draft?.menu_price_base ) ??
			normalizePriceValue(
				menu?.meta?.vkbm_base_price ??
					menu?.meta?._vkbm_base_price ??
					menu?._vkbm_base_price ??
					menu?.price
			);

		const currencySymbolValue =
			currencySymbol.trim() !== '' ? currencySymbol : null;

		// #503: 複数人一括予約を使うメニュー（料金区分なし）では、見出しに「単価 × 人数」、
		// 金額に小計を出し、内訳を足すと合計（サーバーが 基本料金 × 人数 ＋ 指名料 で計算）になるようにする。
		// 判定は予約画面（app.js の allowMultipleGuests）と同じメニューの設定値を使う。
		// メニュー情報の取得に失敗した場合でも、2名以上の予約なら複数人一括予約として扱う。
		const draftGuests = Math.max(
			1,
			Math.floor( Number( draft?.guests ) || 1 )
		);
		const hasDraftGuestTiers =
			Array.isArray( draft?.guest_tiers ) && draft.guest_tiers.length > 0;
		// 料金の単位が「1ツアーあたり」の予約は、人数を掛けず基本料金そのまま（#1002）。
		// 下書きの price_unit は、サーバーが下書きを読み出した時点のメニュー設定（Service_Menu_Post_Type::get_price_unit()）を返す。
		const isPerBooking = draft?.price_unit === 'per_booking';
		const isMultiGuest = isMultiGuestFlatPricing( {
			allowMultipleGuests: Boolean(
				menu?.meta?._vkbm_allow_multiple_guests
			),
			hasPriceTiers: hasDraftGuestTiers,
			guests: draftGuests,
			isPerBooking,
		} );
		const baseRow = buildServiceBasicFeeRow( {
			unitPrice: basePrice,
			guests: draftGuests,
			isMultiGuest,
			isPerBooking,
			// 追加料金を使う1ツアーあたりは、下書きの基本料金に含まれる人数で「ツアー料金（3名まで）」にする（#1175）。
			includedGuests: isPerBooking
				? Number( draft?.extra_guest?.included_guests ) || 0
				: 0,
			currencySymbol: currencySymbolValue,
			guestsUnitLabel: menuGuestsUnitLabel,
		} );

		let formattedBase = '';
		if ( isMultiGuest && baseRow.amount !== null ) {
			// 小計はサーバーの整形済み金額（1名分）が使えないため、ここで整形して税表記を付ける。
			formattedBase = ensureTaxLabel(
				formatCurrency( baseRow.amount, currencySymbolValue )
			);
		} else if (
			typeof draft?.menu_price_formatted === 'string' &&
			draft.menu_price_formatted.trim() !== ''
		) {
			formattedBase = draft.menu_price_formatted;
		} else if ( basePrice !== null ) {
			formattedBase = ensureTaxLabel(
				formatCurrency( basePrice, currencySymbolValue )
			);
		}

		const nominationFee = nominationEnabledForMenu
			? normalizePriceValue( draft?.nomination_fee ) ?? 0
			: 0;
		const formattedNomination =
			typeof draft?.nomination_fee_formatted === 'string' &&
			draft.nomination_fee_formatted.trim() !== ''
				? draft.nomination_fee_formatted
				: ensureTaxLabel(
						formatCurrency( nominationFee, currencySymbolValue )
				  );

		// 1ツアーあたりで規定人数を超えた分の追加料金（#1003）。サーバーが基本料金に含まれる人数を除いて求めた、
		// 超過した人がいる区分と超過人数（draft.extra_guest.tiers）をそのまま使う。
		const extraGuestTiers =
			isPerBooking && Array.isArray( draft?.extra_guest?.tiers )
				? draft.extra_guest.tiers.filter(
						( tier ) => Math.floor( Number( tier?.count ) || 0 ) > 0
				  )
				: [];

		// 合計はサーバーの計算値を正とし、無いときだけ下書き計算と同じ式で補う
		// （区分なし: 基本料金 × 人数 ＋ 指名料 ＋ 貸し切り料金、区分あり: 区分小計の合計 ＋ 指名料 ＋ 貸し切り料金、
		// 1ツアーあたり: 基本料金 ＋ 追加料金 ＋ 指名料 ＋ 貸し切り料金）。
		const totalPrice =
			normalizePriceValue( draft?.total_price ) ??
			calculateBaseFeeTotal( {
				basePrice,
				guests: isMultiGuest ? draftGuests : 1,
				nominationFee,
				exclusiveFee: draft?.user_exclusive
					? normalizePriceValue( draft?.exclusive_fee ) ?? 0
					: 0,
				tiersSubtotal: hasDraftGuestTiers
					? sumPriceTierSubtotals( draft.guest_tiers )
					: null,
				isPerBooking,
				extraGuestSubtotal: sumPriceTierSubtotals( extraGuestTiers ),
			} );
		const formattedTotal =
			typeof draft?.total_price_formatted === 'string' &&
			draft.total_price_formatted.trim() !== ''
				? draft.total_price_formatted
				: totalPrice !== null
				? ensureTaxLabel(
						formatCurrency( totalPrice, currencySymbolValue )
				  )
				: '';

		// #503: 料金区分ありの予約は、予約画面の料金欄と同じ「区分名（単価 × 人数）」＋小計で表示する。
		// 0名の区分は省く。小計の金額はサーバーの整形済み値（税表記込み）を優先する。
		// 1ツアーあたりは料金区分が追加料金の単価のため、区分ごとの行ではなくツアー料金の行と追加料金の行で出す（#1003）。
		const tiersWithGuests =
			hasDraftGuestTiers && ! isPerBooking
				? draft.guest_tiers.filter(
						( tier ) => Math.floor( Number( tier?.count ) || 0 ) > 0
				  )
				: [];
		const tierRows = buildPriceTierRows( {
			tiers: tiersWithGuests,
			currencySymbol: currencySymbolValue,
			guestsUnitLabel: menuGuestsUnitLabel,
		} ).map( ( tierRow, index ) => {
			const subtotalFormatted =
				tiersWithGuests[ index ]?.subtotal_formatted;
			return {
				label: tierRow.label,
				labelParts: tierRow.labelParts,
				value:
					typeof subtotalFormatted === 'string' &&
					subtotalFormatted.trim() !== ''
						? subtotalFormatted
						: ensureTaxLabel(
								formatCurrency(
									tierRow.amount,
									currencySymbolValue
								)
						  ),
			};
		} );

		// 追加料金の行（「追加料金（子供 ¥1,500 × 1名）」と小計）。小計の金額はサーバーの整形済み値（税表記込み）を優先する。
		const extraGuestRows = buildExtraGuestFeeRows( {
			extraTiers: extraGuestTiers,
			currencySymbol: currencySymbolValue,
			guestsUnitLabel: menuGuestsUnitLabel,
		} ).map( ( extraRow, index ) => {
			const subtotalFormatted =
				extraGuestTiers[ index ]?.subtotal_formatted;
			return {
				label: extraRow.label,
				labelParts: extraRow.labelParts,
				value:
					typeof subtotalFormatted === 'string' &&
					subtotalFormatted.trim() !== ''
						? subtotalFormatted
						: ensureTaxLabel(
								formatCurrency(
									extraRow.amount,
									currencySymbolValue
								)
						  ),
			};
		} );

		return {
			tierRows,
			extraGuestRows,
			baseRowLabel: baseRow.label,
			baseRowLabelParts: baseRow.labelParts,
			baseLabel: formattedBase,
			nominationLabel: formattedNomination,
			totalLabel: formattedTotal,
		};
	}, [
		draft,
		menu,
		nominationEnabledForMenu,
		taxLabelText,
		currencySymbol,
		menuGuestsUnitLabel,
	] );

	useEffect( () => {
		if ( ! draftToken ) {
			setLoadError(
				__(
					'The URL does not include a temporary reservation data parameter. Please try again from the reservation page.',
					'vk-booking-manager'
				)
			);
			setLoading( false );
			return;
		}

		setLoading( true );
		setLoadError( '' );
		setLoadErrorCode( '' );
		apiFetch( { path: `/vkbm/v1/drafts/${ draftToken }` } )
			.then( ( data ) => {
				setDraft( data );
				// 退避した入力値は、最初の取得で下書きのメニューと照合できたときだけ戻す。
				let saved = null;
				if ( savedFieldsStateRef.current === 'pending' ) {
					try {
						saved = loadConfirmFields(
							window.sessionStorage,
							draftToken,
							data?.menu_id,
							Date.now(),
							true
						);
					} catch ( error ) {
						saved = null;
					}
					savedFieldsStateRef.current = saved ? 'restored' : 'none';
				}
				if ( saved ) {
					menuChangedRestoreRef.current = Boolean(
						saved.previousMenuId
					);
					setMemo( saved.memo );
					setAttendeeName( saved.attendeeName );
					setCustomFieldValues( saved.customFields );
					// 利用者が編集した住所だけを戻し、空欄にした場合もプロフィール住所で上書きさせない。
					// 編集していなければ、ログイン後などにプロフィール住所の自動入力に任せる。
					if ( saved.customerAddressEdited ) {
						setCustomerAddress( saved.customerAddress );
					}
					setGuestContact( saved.guestContact );
					setCustomerName( saved.customerName );
					setCustomerPhone( saved.customerPhone );
					setProviderNote( saved.providerNote );
					if ( saved.paymentMethod ) {
						setPaymentMethod( saved.paymentMethod );
					}
					setFavoriteOptIn( saved.favoriteOptIn );
					setSavedFields( saved );
				} else if ( savedFieldsStateRef.current !== 'restored' ) {
					// 権限の確定による再取得で、戻した入力値を消さない。
					setMemo( data?.memo || '' );
					setAttendeeName( '' );
					// 退避データが無いときは、下書きに保存した回答を初期値にする（#1147）。
					setCustomFieldValues(
						normalizeCustomFieldValues( data?.custom_fields )
					);
				}
				const agreedAll = Boolean( data?.agree_terms );
				setAgreeCancellationPolicy(
					data?.agree_cancellation_policy !== undefined
						? Boolean( data?.agree_cancellation_policy )
						: agreedAll
				);
				setAgreeTermsOfService(
					data?.agree_terms_of_service !== undefined
						? Boolean( data?.agree_terms_of_service )
						: agreedAll
				);
			} )
			.catch( ( error ) => {
				// 所有者違いと期限切れは同じ選び直しが必要なので、同じ案内にする。
				if (
					error?.code === 'forbidden_draft' ||
					error?.code === 'draft_not_found'
				) {
					setLoadErrorCode( error.code );
					setLoadError( true );
					return;
				}
				setLoadError(
					resolveApiErrorMessage(
						error,
						__(
							"Couldn't load temporary reservation data. Please try again from the reservation page.",
							'vk-booking-manager'
						),
						canManageReservations
					)
				);
			} )
			.finally( () => setLoading( false ) );
	}, [ draftToken, canManageReservations ] );

	useEffect( () => {
		let isMounted = true;

		apiFetch( { path: '/vkbm/v1/provider-settings' } )
			.then( ( response ) => {
				if ( ! isMounted ) {
					return;
				}

				if (
					typeof response?.resource_label_singular === 'string' &&
					response.resource_label_singular.trim() !== ''
				) {
					setResourceLabelSingular(
						response.resource_label_singular
					);
				} else {
					setResourceLabelSingular(
						__( 'Staff', 'vk-booking-manager' )
					);
				}

				setProviderCancellationPolicy(
					typeof response?.cancellation_policy === 'string'
						? response.cancellation_policy
						: ''
				);
				setProviderTermsOfService(
					typeof response?.terms_of_service === 'string'
						? response.terms_of_service
						: ''
				);
				setFooterSettings( extractFooterSettings( response ) );
				setGuestEmailVerificationRequired(
					response?.guest_email_verification_required !== false
				);
				setProviderPaymentMethod(
					typeof response?.payment_method === 'string'
						? response.payment_method
						: ''
				);
				setAttendeeNameMode(
					[ 'optional', 'required' ].includes(
						response?.booking_attendee_name_mode
					)
						? response.booking_attendee_name_mode
						: 'disabled'
				);
				setCustomFieldDefinitions(
					normalizeCustomFieldDefinitions(
						response?.booking_custom_fields
					)
				);
				if (
					typeof response?.booking_attendee_name_label === 'string' &&
					response.booking_attendee_name_label.trim() !== ''
				) {
					setAttendeeNameLabel(
						response.booking_attendee_name_label
					);
				}
				setPendingCompleteMessage(
					typeof response?.booking_complete_message_pending ===
						'string'
						? response.booking_complete_message_pending
						: ''
				);
				setProviderName(
					typeof response?.provider_name === 'string'
						? response.provider_name
						: ''
				);
				setProviderLogoUrl(
					typeof response?.provider_logo_url === 'string'
						? response.provider_logo_url
						: ''
				);
				setProviderLogoWidth(
					Number( response?.provider_logo_width ) > 0
						? Number( response.provider_logo_width )
						: 0
				);
				setShowProviderLogo(
					Boolean( response?.reservation_show_provider_logo )
				);
				setShowProviderName(
					Boolean( response?.reservation_show_provider_name )
				);
				// #391: 指名の可否そのものはメニュー単位の draft.nomination_enabled を使うため、
				// ここではサイト全体の staff_enabled を別 state に保持しない（二重管理を避ける）。

				// 指名関連ラベルを設定値から取得する。空の場合は翻訳デフォルト値を使用する。
				if (
					typeof response?.no_nomination_label === 'string' &&
					response.no_nomination_label.trim() !== ''
				) {
					setNoNominationLabel( response.no_nomination_label );
				}
				if (
					typeof response?.nomination_fee_label === 'string' &&
					response.nomination_fee_label.trim() !== ''
				) {
					setNominationFeeLabel( response.nomination_fee_label );
				}

				// Set the other conditions label from provider settings.
				// 基本設定のその他条件ラベルを設定する。
				if (
					typeof response?.other_conditions_label === 'string' &&
					response.other_conditions_label.trim() !== ''
				) {
					setOtherConditionsLabel( response.other_conditions_label );
				}

				// 数量の見出し。REST が実効値を返すが、念のため空ならデフォルトへフォールバックする。
				if (
					typeof response?.guests_count_label === 'string' &&
					response.guests_count_label.trim() !== ''
				) {
					setGuestsCountLabel( response.guests_count_label );
				}
				// 数量の単位。REST が実効値（null はロケール既定に解決済み）を返す。
				// 空文字は単位なしを意味するため、空判定でのフォールバックは行わない。
				if ( typeof response?.guests_unit_label === 'string' ) {
					setGuestsUnitLabel( response.guests_unit_label );
				}
				// メニューの呼び方（既定のままなら空文字）。
				setMenuLabel( resolveMenuLabels( response ).menuLabel );

				setTaxLabelText(
					typeof response?.tax_label_text === 'string'
						? response.tax_label_text
						: ''
				);
				setCurrencySymbol(
					typeof response?.currency_symbol === 'string'
						? response.currency_symbol
						: ''
				);
				if (
					! reservationPageUrl &&
					typeof response?.reservation_page_url === 'string'
				) {
					setResolvedReservationPageUrl(
						response.reservation_page_url
					);
				}
				setAddressRequired(
					response?.lodging_address_required !== false
				);
				setPhoneRequired( response?.customer_phone_required !== false );
				setBookingCustomerMode(
					normalizeBookingCustomerMode(
						response?.booking_customer_mode
					)
				);
			} )
			.catch( () => {
				// Ignore provider settings fetch errors (fallback to defaults).
			} )
			.finally( () => {
				if ( isMounted ) {
					setProviderSettingsSettled( true );
				}
			} );

		return () => {
			isMounted = false;
		};
	}, [ reservationPageUrl ] );

	useEffect( () => {
		if ( ! draft?.menu_id ) {
			setMenu( null );
			return;
		}
		apiFetch( {
			path: `/vkbm/v1/service-menus/${ draft.menu_id }?_fields=id,title,meta`,
		} )
			.then( ( response ) => setMenu( response ) )
			.catch( () => setMenu( null ) );
	}, [ draft?.menu_id ] );

	useEffect( () => {
		if ( ! draft?.resource_id || ! nominationEnabledForMenu ) {
			setStaff( null );
			return;
		}
		apiFetch( {
			path: `/vkbm/v1/resources/${ draft.resource_id }?_fields=id,title,meta`,
		} )
			.then( ( response ) => setStaff( response ) )
			.catch( () => setStaff( null ) );
	}, [ draft?.resource_id, nominationEnabledForMenu ] );

	useEffect( () => {
		let isMounted = true;

		if ( ! isLoggedIn ) {
			currentUserRequest.current = null;
			setCurrentUser( null );
			setCanManageReservations( false );
			setLogoutUrl( '' );
			setShiftDashboardUrl( '' );
			setSettingsUrl( '' );
			return () => {
				isMounted = false;
			};
		}

		if (
			userBootstrap &&
			typeof userBootstrap === 'object' &&
			typeof userBootstrap.logoutUrl === 'string' &&
			typeof userBootstrap.shiftDashboardUrl === 'string'
		) {
			setCanManageReservations(
				Boolean( userBootstrap.canManageReservations )
			);
			setLogoutUrl( userBootstrap.logoutUrl || '' );
			setShiftDashboardUrl( userBootstrap.shiftDashboardUrl || '' );
			setSettingsUrl( userBootstrap.settingsUrl || '' );
			if ( ! draft?.lodging || userBootstrap.canManageReservations ) {
				return () => {
					isMounted = false;
				};
			}
		}

		const currentUrl = getCurrentUrl();
		const path = buildApiPath( '/vkbm/v1/current-user', {
			redirect: currentUrl || undefined,
		} );

		// 住所は本人情報 API から取得し、既存の取得と共有する。
		if ( ! currentUserRequest.current ) {
			currentUserRequest.current = apiFetch( { path } );
		}
		const request = currentUserRequest.current;
		request
			.then( ( response ) => {
				if ( ! isMounted ) {
					return;
				}

				// 権限と住所は同じ取得結果を共有する。
				setCurrentUser( response );
				setCanManageReservations(
					Boolean( response?.can_manage_reservations )
				);
				setLogoutUrl( response?.logout_url || '' );
				setShiftDashboardUrl( response?.shift_dashboard_url || '' );
				setSettingsUrl( response?.settings_url || '' );
			} )
			.catch( () => {
				// 失敗した取得だけを解除し、effect の再実行で再取得できるようにする。
				if ( currentUserRequest.current === request ) {
					currentUserRequest.current = null;
				}
				if ( isMounted ) {
					setCurrentUser( null );
					if ( userBootstrap ) {
						return;
					}
					setCanManageReservations( false );
					setLogoutUrl( '' );
					setShiftDashboardUrl( '' );
					setSettingsUrl( '' );
				}
			} );

		return () => {
			isMounted = false;
		};
	}, [ isLoggedIn, Boolean( draft?.lodging ) ] );

	useEffect( () => {
		if ( ! canManageReservations ) {
			return;
		}

		if ( authMode === 'profile' || authMode === 'bookings' ) {
			setAuthMode( '' );
		}
	}, [ canManageReservations, authMode ] );

	// 代理予約の権限が外れたときだけ顧客情報を消す（後から権限が確定しても、戻した入力値は残す）。
	const previousCanManageRef = useRef( canManageReservations );
	useEffect( () => {
		if ( previousCanManageRef.current && ! canManageReservations ) {
			setCustomerName( '' );
			setCustomerPhone( '' );
			setProviderNote( '' );
		}
		previousCanManageRef.current = canManageReservations;
	}, [ canManageReservations ] );

	const getCurrentUrl = () => {
		if ( typeof window === 'undefined' ) {
			return '';
		}
		return window.location.href;
	};

	const buildModeUrl = ( mode ) => {
		if ( typeof window === 'undefined' ) {
			return '';
		}

		const url = new URL( window.location.href );
		if ( mode ) {
			url.searchParams.set( 'vkbm_auth', mode );
		} else {
			url.searchParams.delete( 'vkbm_auth' );
		}
		return url.toString();
	};

	const buildReservationModeUrl = useCallback(
		( mode ) => {
			if ( typeof window === 'undefined' ) {
				return '';
			}

			const baseUrl =
				resolvedReservationPageUrl || reservationPageUrl || '';
			const url = baseUrl
				? new URL( baseUrl, window.location.origin )
				: new URL( window.location.href );

			if ( mode ) {
				url.searchParams.set( 'vkbm_auth', mode );
			} else {
				url.searchParams.delete( 'vkbm_auth' );
			}

			url.searchParams.delete( 'draft' );

			return url.toString();
		},
		[ resolvedReservationPageUrl, reservationPageUrl ]
	);

	const toggleAuthMode = useCallback(
		( mode ) => {
			const nextMode = mode === authMode ? '' : mode;
			setAuthMode( nextMode );
			if ( typeof window === 'undefined' ) {
				return;
			}

			const url = new URL( window.location.href );
			if ( nextMode ) {
				url.searchParams.set( 'vkbm_auth', nextMode );
			} else {
				url.searchParams.delete( 'vkbm_auth' );
			}
			window.history.replaceState( null, '', url.toString() );
		},
		[ authMode ]
	);

	const handleBookingsClick = useCallback( () => {
		const target = buildReservationModeUrl( 'bookings' );
		if ( target ) {
			window.location.href = target;
			return;
		}
		toggleAuthMode( 'bookings' );
	}, [ buildReservationModeUrl, toggleAuthMode ] );

	const handleProfileClick = useCallback( () => {
		const target = buildReservationModeUrl( 'profile' );
		if ( target ) {
			window.location.href = target;
			return;
		}
		toggleAuthMode( 'profile' );
	}, [ buildReservationModeUrl, toggleAuthMode ] );

	const handleBackClick = useCallback( () => {
		const target = buildReservationModeUrl( '' );
		if ( target ) {
			window.location.href = target;
			return;
		}
		toggleAuthMode( '' );
	}, [ buildReservationModeUrl, toggleAuthMode ] );

	useEffect( () => {
		if ( ! authMode ) {
			setAuthFormHtml( '' );
			return;
		}

		if ( authMode === 'bookings' ) {
			setAuthFormHtml( '' );
			return;
		}

		const requiresLogin = authMode === 'profile' || authMode === 'bookings';
		if ( requiresLogin && ! isLoggedIn ) {
			setAuthFormHtml( '' );
			return;
		}

		if ( ! requiresLogin && isLoggedIn ) {
			setAuthFormHtml( '' );
			return;
		}

		// issue #512 植草指摘（ちらつき対策）: サーバー側フォールバックのエラー文を
		// 初回の auth-form 取得中は消さない（=まだ login_error パラメータを送っておらず、
		// かつ引き継いだ初期エラー文がある場合だけ）。それ以外（モード切替の再取得等）
		// は従来どおり毎回クリアする。
		const includeInitialLoginError =
			authMode === 'login' &&
			!! initialLoginError &&
			! initialLoginErrorSentRef.current;

		// issue #516: 会員登録失敗トークンも、初回の auth-form 取得時だけ送る。
		const includeInitialRegistrationErrorKey =
			authMode === 'register' &&
			!! initialRegistrationErrorKey &&
			! initialRegistrationErrorSentRef.current;

		setAuthLoading( true );
		if ( ! includeInitialLoginError ) {
			setAuthError( '' );
		}
		setAuthFormHtml( '' );

		const params = new URLSearchParams();
		params.set( 'type', authMode );
		const redirectUrl = getCurrentUrl();
		if ( redirectUrl ) {
			params.set( 'redirect', redirectUrl );
		}
		if ( authMode === 'login' ) {
			params.set( 'register_url', buildModeUrl( 'register' ) );

			// issue #512: サーバーで判明したログイン失敗コードは、初回の auth-form
			// 取得時だけ渡す。モード切替等での再取得では渡さない。
			if ( includeInitialLoginError ) {
				params.set( 'login_error', initialLoginError );
			}
		} else if ( authMode === 'register' ) {
			params.set( 'login_url', buildModeUrl( 'login' ) );

			// issue #516: `vkbm_registration_errors` Cookie の代わりに、サーバー側
			// transient への鍵となるトークンを渡す。トークンだけでは中身（エラー文・
			// 入力値）は分からない。
			if ( includeInitialRegistrationErrorKey ) {
				params.set(
					'registration_error_key',
					initialRegistrationErrorKey
				);
			}
		}

		initialLoginErrorSentRef.current = true;
		initialRegistrationErrorSentRef.current = true;

		apiFetch( {
			path: `/vkbm/v1/auth-form?${ params.toString() }`,
			cache: 'no-store',
			credentials: 'same-origin',
		} )
			.then( ( response ) => {
				const html = response?.html || '';
				const message = response?.message || '';

				setAuthFormHtml( html );

				if ( html ) {
					// issue #512: 実フォーム（エラー欄込み）が取得できたら、初期表示用の
					// トップレベルのエラー文は不要になるため消す（二重表示防止）。
					setAuthError( '' );
				} else if ( authMode === 'register' && message ) {
					setAuthError( message );
				}
			} )
			.catch( ( error ) => {
				setAuthError(
					resolveApiErrorMessage(
						error,
						__(
							'The form could not be displayed.',
							'vk-booking-manager'
						),
						canManageReservations
					)
				);
			} )
			.finally( () => setAuthLoading( false ) );
	}, [
		authMode,
		isLoggedIn,
		canManageReservations,
		initialLoginError,
		initialRegistrationErrorKey,
	] );

	// issue #512: 植草提案。auth-form の HTML（ログイン失敗文を含む）が描画されたら、
	// その中のエラー要素（role="alert"。Auth_Shortcodes::render_error_list() が
	// tabindex="-1" 付きで出力）へ一度だけフォーカスし、スクリーンリーダー利用者にも
	// 気づけるようにする。REST 応答待ちの間は authFormHtml が空のままのため消えない。
	useEffect( () => {
		if ( ! authFormHtml || ! authFormContainerRef.current ) {
			return;
		}

		const errorEl =
			authFormContainerRef.current.querySelector( '[role="alert"]' );
		if ( errorEl ) {
			errorEl.focus();
		}
	}, [ authFormHtml ] );

	const handleCancelBooking = useCallback(
		( bookingId ) => {
			const id = Number( bookingId ) || 0;
			if ( ! id || cancellingBookingId ) {
				return;
			}

			if (
				typeof window !== 'undefined' &&
				! window.confirm(
					__(
						'Do you want to cancel this reservation?',
						'vk-booking-manager'
					)
				)
			) {
				return;
			}

			setCancellingBookingId( id );
			setBookingsError( '' );

			apiFetch( {
				path: `/vkbm/v1/my-bookings/${ id }/cancel`,
				method: 'POST',
			} )
				.then( () => {
					window.dispatchEvent( new Event( 'vkbm-ticket-refresh' ) );
					setBookings( ( current ) =>
						Array.isArray( current )
							? current.filter(
									( booking ) => Number( booking?.id ) !== id
							  )
							: []
					);
				} )
				.catch( ( error ) => {
					setBookingsError(
						resolveApiErrorMessage(
							error,
							__(
								'I was unable to cancel my reservation.',
								'vk-booking-manager'
							),
							canManageReservations
						)
					);
				} )
				.finally( () => {
					setCancellingBookingId( 0 );
				} );
		},
		[ cancellingBookingId, canManageReservations ]
	);

	useEffect( () => {
		if (
			isLoggedIn &&
			authMode &&
			authMode !== 'profile' &&
			authMode !== 'bookings'
		) {
			setAuthMode( '' );
		}

		if (
			! isLoggedIn &&
			( authMode === 'profile' || authMode === 'bookings' )
		) {
			setAuthMode( '' );
		}
	}, [ isLoggedIn, authMode ] );

	useEffect( () => {
		let isMounted = true;

		if ( ! isLoggedIn || authMode !== 'bookings' ) {
			return () => {
				isMounted = false;
			};
		}

		setBookingsLoading( true );
		setBookingsError( '' );

		apiFetch( { path: '/vkbm/v1/my-bookings' } )
			.then( ( response ) => {
				if ( ! isMounted ) {
					return;
				}

				setBookings( Array.isArray( response ) ? response : [] );
			} )
			.catch( () => {
				if ( ! isMounted ) {
					return;
				}

				setBookings( [] );
				setBookingsError(
					__(
						'The reservation list could not be loaded.',
						'vk-booking-manager'
					)
				);
			} )
			.finally( () => {
				if ( isMounted ) {
					setBookingsLoading( false );
				}
			} );

		return () => {
			isMounted = false;
		};
	}, [ authMode, isLoggedIn ] );

	// 今回の予約内容（メニュー＋指名スタッフ）をお気に入り（いつもの）に登録する。
	// 確認画面のチェックボックスがONのとき、予約確定後に呼び出す。
	// 完了後にリダイレクトする場合に待ち合わせできるよう、Promise を返す。
	const registerFavorite = () => {
		const favoriteMenuId = Number( draft?.menu_id ) || 0;
		if ( favoriteMenuId <= 0 ) {
			return Promise.resolve();
		}

		setFavoriteError( '' );

		return apiFetch( {
			path: '/vkbm/v1/favorites',
			method: 'POST',
			data: {
				menu_id: favoriteMenuId,
				// 実際に指名した予約（is_staff_preferred=true）のときだけスタッフIDを送る。
				// おまかせ・指名なし・無料版・メニュー単位で指名OFFのときは is_staff_preferred=false のため 0 を送る。
				// サーバ側（draft.is_staff_preferred）で既に確定済みの値なので、フロント側で
				// 指名可否（nominationEnabledForMenu）を重ねて判定する必要はない。
				resource_id: draft?.is_staff_preferred
					? Number( draft?.resource_id ) || 0
					: 0,
			},
		} )
			.then( () => {
				setFavoriteSaved( true );
			} )
			.catch( ( error ) => {
				// 重複登録（既にお気に入り済み）も登録済み扱いにする。
				if ( error?.code === 'duplicate_favorite' ) {
					setFavoriteSaved( true );
					return;
				}
				setFavoriteError(
					resolveApiErrorMessage(
						error,
						__(
							'Could not add to favorites.',
							'vk-booking-manager'
						),
						canManageReservations
					)
				);
			} );
	};

	// 未ログインで、受付方法が「ゲストのみ」または「どちらでも」のとき、会員登録せずに予約するための「お客様情報」欄を出す。
	// 「どちらでも」では、ログイン・新規登録の欄へ切り替えている間だけ出さない。
	const isGuestBookingAvailable =
		! draft?.ticket_required &&
		! isLoggedIn &&
		bookingCustomerMode !== BOOKING_CUSTOMER_MODE.MEMBER;
	// 未ログインのお客様に出す [新規登録]（「どちらでも」の案内・ログイン／新規登録の切り替え）は、
	// ユーザー登録を受け付けているときだけ出す（#1121。ヘッダーナビと同じ値を見る）。
	const guestCanRegister = readGuestAuthSettings().usersCanRegister;
	const showGuestForm =
		isGuestBookingAvailable &&
		( bookingCustomerMode === BOOKING_CUSTOMER_MODE.GUEST ||
			( authMode !== 'login' && authMode !== 'register' ) );

	// お客様情報欄の入力を更新する（直したいエラーだけ消す）。
	const handleGuestContactChange = ( field, value ) => {
		setGuestContact( ( current ) => ( { ...current, [ field ]: value } ) );
		setGuestErrors( ( current ) => ( { ...current, [ field ]: '' } ) );
	};

	// 最初にエラーのある欄へフォーカスを移す。
	const focusFirstGuestError = ( errors ) => {
		const target = errors.name
			? guestNameRef
			: errors.email
			? guestEmailRef
			: guestPhoneRef;
		window.setTimeout( () => target.current?.focus(), 0 );
	};

	/**
	 * 予約者の連絡先（ゲストのお客様情報・代理予約のお名前・住所）を表示順に確かめる。
	 * エラーがあれば欄の直下に出し、最初にエラーのある欄へフォーカスを移す。
	 *
	 * @return {boolean} エラーが無ければ true。
	 */
	const validateContactFields = () => {
		// ゲスト予約: お名前・メールアドレスは必須。電話番号は設定で必須のときだけ必須。
		if ( showGuestForm ) {
			const errors = validateGuestContact( guestContact, phoneRequired );
			setGuestErrors( errors );
			if ( hasGuestContactErrors( errors ) ) {
				focusFirstGuestError( errors );
				return false;
			}
		}

		// 代理予約: お客様のお名前は必須。
		if ( canManageReservations ) {
			if ( ! customerName.trim() ) {
				setCustomerNameError(
					__(
						'Please enter the customer name.',
						'vk-booking-manager'
					)
				);
				setCustomerNameFocusRequest( ( request ) => request + 1 );
				return false;
			}
			setCustomerNameError( '' );
		}

		// 宿泊の住所（ゲスト・会員・代理予約の共通）。
		return validateAddress();
	};

	const validateAddress = () => {
		if ( draft?.lodging ) {
			const error = validateCustomerAddress(
				customerAddress,
				addressRequired
			);
			setAddressError( error );
			if ( error ) {
				setSubmitError( '' );
				setTicketSubmitFailure( null );
				addressRef.current?.focus();
				return false;
			}
		}

		return true;
	};

	/**
	 * サーバーが返した予約時の入力項目のエラーを、該当の欄の直下に出す。
	 *
	 * 画面に無い項目のエラーが含まれるとき（確認画面を開いている間に項目が追加された場合など）は、
	 * provider-settings を取り直して項目の定義を入れ替えてから出す。取り直しても出せない項目が残るときは、
	 * 再読み込みを促す文言を送信エラーに出す。
	 *
	 * @param {Object<string, string>} fields 項目 ID => エラーメッセージ。
	 * @return {Promise<boolean>} エラーを画面に出したら true（呼び出し側は汎用の送信エラーを出さない）。
	 */
	const applyServerCustomFieldErrors = async ( fields ) => {
		const ids = Object.keys( normalizeCustomFieldValues( fields ) );
		if ( ! ids.length ) {
			return false;
		}
		const hasField = ( definitions, id ) =>
			filterCustomFieldDefinitions( definitions, draft?.menu_id ).some(
				( definition ) => definition.id === id
			);

		// 項目の追加だけでなく選択肢の変更も反映するため、今の設定を取り直す。
		let definitions = customFieldDefinitions;
		if ( ids.length ) {
			try {
				const response = await apiFetch( {
					path: '/vkbm/v1/provider-settings',
				} );
				definitions = normalizeCustomFieldDefinitions(
					response?.booking_custom_fields
				);
				setCustomFieldDefinitions( definitions );
			} catch ( refreshError ) {
				// 取り直せないときは、下の再読み込みの案内に任せる。
			}
		}

		if ( ids.some( ( id ) => ! hasField( definitions, id ) ) ) {
			setSubmitError(
				__(
					'The booking input items have been changed. Please reload the page and enter them again.',
					'vk-booking-manager'
				)
			);
			return true;
		}

		const nextErrors = {};
		ids.forEach( ( id ) => {
			nextErrors[ id ] = fields[ id ];
		} );
		setCustomFieldErrors( nextErrors );
		setSubmitError( '' );
		setTicketSubmitFailure( null );
		const first = definitions.find(
			( definition ) => nextErrors[ definition.id ]
		);
		setCustomFieldFocusRequest( { id: first.id } );
		return true;
	};

	// 会員登録せずに予約する申し込みを送る。確認メールのリンクを開くまで、予約は作られない。
	// お客様情報・住所の検査は、呼び出し元の handleConfirm で validateContactFields() が済ませている。
	const handleGuestSubmit = async ( agreement ) => {
		setSubmitting( true );
		setSubmitError( '' );
		setTicketSubmitFailure( null );

		try {
			const response = await postGuestBooking(
				buildGuestBookingPayload( {
					customerAddress: draft?.lodging
						? customerAddress
						: undefined,
					draftToken,
					contact: guestContact,
					honeypot: guestHoneypot,
					memo,
					attendeeName,
					customFields: buildCustomFieldsPayload(
						applicableCustomFieldDefinitions,
						customFieldValues
					),
					...agreement,
				} )
			);
			if ( response?.status === 'tentative_created' ) {
				setGuestEmailVerificationRequired( false );
				setCreatedStatus( 'pending' );
				setSuccess( true );
			} else {
				setGuestSent( {
					email: response?.email || guestContact.email.trim(),
					expiresAt: response?.expires_at || '',
				} );
			}
			try {
				clearConfirmFields( window.sessionStorage, draftToken );
			} catch ( error ) {
				// 保存領域が使えない環境では削除を省く。
			}
		} catch ( error ) {
			// メールアドレスの誤りは、該当の欄の直下に出して戻る。
			if (
				error?.code === CUSTOM_FIELD_INVALID_CODE &&
				( await applyServerCustomFieldErrors( error?.data?.fields ) )
			) {
				// 予約時の入力項目のエラーは、該当の欄の直下に出した。
			} else if ( error?.code === 'guest_email_invalid' ) {
				const emailErrors = {
					name: '',
					email: error.message,
					phone: '',
				};
				setGuestErrors( emailErrors );
				focusFirstGuestError( emailErrors );
			} else {
				setSubmitError(
					resolveApiErrorMessage(
						error,
						__(
							'The confirmation email could not be sent.',
							'vk-booking-manager'
						),
						false
					)
				);
			}
		} finally {
			setSubmitting( false );
		}
	};

	// 「メールアドレスを修正して送り直す」: 送信後の画面を閉じ、お名前・電話番号を残したままお客様情報欄へ戻し、メールアドレス欄へフォーカスする。
	const handleGuestResend = () => {
		setGuestSent( null );
		setSubmitError( '' );
		setTicketSubmitFailure( null );
		setGuestEmailFocusRequest( ( request ) => request + 1 );
	};

	// 日時を選び直す前に、確認画面だけが持つ入力値を同じタブへ退避する。
	const handleReselectDatetime = () => {
		try {
			// 規約への同意は、選び直した内容で改めて確認してもらうため退避しない。
			saveConfirmFields(
				window.sessionStorage,
				draftToken,
				draft?.menu_id,
				{
					memo,
					attendeeName,
					customFields: customFieldValues,
					customerAddress,
					customerAddressEdited: isCustomerAddressEdited(),
					guestContact,
					customerName,
					customerPhone,
					providerNote,
					paymentMethod,
					favoriteOptIn,
					attendee: {
						selection: attendee.selection,
						manual: attendee.manual,
						save: attendee.save,
					},
				}
			);
		} catch ( error ) {
			// 保存できない環境でも日時の選び直しは妨げない。
		}
	};

	const handleConfirm = async () => {
		if ( ! draftToken || attendeeStale ) {
			return;
		}

		// 入力欄の箱の表示順（予約者の連絡先 → ご利用になる方 → 予約時の入力項目）に確かめ、最初にエラーのある欄へフォーカスを移す。
		// 代理予約の入力漏れは、決済の事前処理を始める前に知らせる。
		if ( ! validateContactFields() ) {
			return;
		}

		const cancellationText =
			typeof providerCancellationPolicy === 'string' &&
			providerCancellationPolicy.trim() !== ''
				? providerCancellationPolicy
				: '';
		const termsText =
			typeof providerTermsOfService === 'string' &&
			providerTermsOfService.trim() !== ''
				? providerTermsOfService
				: '';
		const requiresAgreements = ! canManageReservations;

		if ( attendeeRosterActive ) {
			if ( ! attendee.validate() ) {
				return;
			}
		} else if (
			attendeeNameMode === 'required' &&
			! canManageReservations &&
			attendeeName.trim() === ''
		) {
			setAttendeeNameError(
				sprintf(
					__( 'Please enter %s.', 'vk-booking-manager' ),
					attendeeNameLabel
				)
			);
			window.setTimeout( () => attendeeNameRef.current?.focus(), 0 );
			return;
		}
		setAttendeeNameError( '' );

		// 予約時の入力項目。代理予約では必須を強制しない。エラーは全項目に出し、最初の欄へフォーカスを移す。
		const nextCustomFieldErrors = validateCustomFieldValues(
			applicableCustomFieldDefinitions,
			customFieldValues,
			! canManageReservations
		);
		setCustomFieldErrors( nextCustomFieldErrors );
		const firstCustomFieldError = applicableCustomFieldDefinitions.find(
			( definition ) => nextCustomFieldErrors[ definition.id ]
		);
		if ( firstCustomFieldError ) {
			setCustomFieldFocusRequest( {
				id: firstCustomFieldError.id,
			} );
			return;
		}

		if (
			requiresAgreements &&
			cancellationText &&
			! agreeCancellationPolicy
		) {
			setSubmitError(
				__(
					'You must agree to the cancellation policy.',
					'vk-booking-manager'
				)
			);
			return;
		}

		if ( requiresAgreements && termsText && ! agreeTermsOfService ) {
			setSubmitError(
				__(
					'You must agree to the terms of use.',
					'vk-booking-manager'
				)
			);
			return;
		}

		const agreedAll = requiresAgreements
			? ( ! cancellationText || agreeCancellationPolicy ) &&
			  ( ! termsText || agreeTermsOfService )
			: true;

		// 会員登録せずに予約する場合は、確認メールの申し込みを送って終わる（予約は、メールのリンクを開いたときに作られる）。
		if ( showGuestForm ) {
			await handleGuestSubmit( {
				agreeTerms: agreedAll,
				agreeCancellationPolicy,
				agreeTermsOfService,
			} );
			return;
		}

		setSubmitting( true );
		setSubmitError( '' );
		setAttendeeSubmitFallback( '' );
		setTicketSubmitFailure( null );
		const payload = {
			token: draftToken,
			memo,
			...( attendeeRosterActive
				? attendee.buildPayload()
				: { attendee_name: attendeeName } ),
			...( applicableCustomFieldDefinitions.length
				? {
						custom_fields: buildCustomFieldsPayload(
							applicableCustomFieldDefinitions,
							customFieldValues
						),
				  }
				: {} ),
			agree_terms: agreedAll,
			agree_cancellation_policy: requiresAgreements
				? agreeCancellationPolicy
				: true,
			agree_terms_of_service: requiresAgreements
				? agreeTermsOfService
				: true,
		};

		if ( draft?.lodging ) {
			payload.customer_address_full = customerAddress;
		}
		if ( canManageReservations ) {
			payload.customer_name = customerName;
			payload.customer_phone = customerPhone;
			payload.member_id = ticketMember?.id || 0;
			payload.internal_note = providerNote;
		}
		if ( window.vkbmPaymentConfig?.payment_enabled ) {
			payload.payment_method = draft?.price_hidden
				? 'onsite'
				: paymentMethod;
		}

		// 決済プラグインが window.vkbmOnBeforeConfirm を設定している場合に呼び出す。
		// - false を返すと処理を中断（プラグイン側が決済エラーを表示）。
		// - オブジェクトを返すと payload にマージする（例: payment_intent_id を追加）。
		let paymentHookMerged = false;
		if ( typeof window.vkbmOnBeforeConfirm === 'function' ) {
			let hookResult;
			try {
				hookResult = await window.vkbmOnBeforeConfirm( payload, draft );
			} catch ( hookError ) {
				setSubmitError(
					hookError?.message ||
						__(
							'An error occurred during payment processing.',
							'vk-booking-manager'
						)
				);
				setSubmitting( false );
				return;
			}
			if ( hookResult === false ) {
				setSubmitting( false );
				return;
			}
			if ( hookResult && typeof hookResult === 'object' ) {
				Object.assign( payload, hookResult );
				paymentHookMerged = true;
			}
		}

		// 予約が作成されたか（予約 API が成功応答を返したか）。
		// 成功後の画面遷移などで例外が起きても、予約失敗の通知を送らないために使う。
		let bookingCreated = false;

		apiFetch( {
			path: '/vkbm/v1/bookings',
			method: 'POST',
			data: payload,
			parse: false,
		} )
			.then( async ( response ) => {
				// 成功応答（2xx）なら、この時点で予約は作成済み。本文の読み取りに失敗しても
				// 予約失敗の通知を送らないよう、本文を読む前に記録する。
				if ( response.ok ) {
					bookingCreated = true;
				}

				const raw = await response.text();
				let parsed;
				try {
					parsed = parseJsonWithFallback( raw );
				} catch ( parseError ) {
					parsed = null;
				}

				if ( ! response.ok ) {
					// apiFetch（parse: false）は HTTP エラー時に reject するため通常ここには来ないが、
					// 念のため catch 側と同じ形（status / code / message）の失敗として扱う。
					// Log error only in development mode
					if ( process.env.NODE_ENV === 'development' ) {
						// eslint-disable-next-line no-console
						console.error( 'vkbm booking confirm: request failed', {
							status: response?.status,
							parsed,
							raw,
						} );
					}
					const failureError = new Error(
						typeof parsed?.message === 'string'
							? parsed.message
							: ''
					);
					failureError.code =
						typeof parsed?.code === 'string' ? parsed.code : '';
					failureError.status = response.status;
					failureError.data = parsed?.data;
					throw failureError;
				}

				setConsumedTicket( parsed?.ticket_summary || null );
				setCreatedStatus( parsed?.status || '' );
				setSuccess( true );
				try {
					clearConfirmFields( window.sessionStorage, draftToken );
				} catch ( error ) {
					// 保存領域が使えない環境では削除を省く。
				}

				// 完了後のリダイレクト処理。
				const navigate = () => {
					if ( ! redirectUrl ) {
						return;
					}
					const target = new URL(
						redirectUrl,
						typeof window !== 'undefined'
							? window.location.origin
							: undefined
					);
					if ( parsed?.booking_id ) {
						target.searchParams.set(
							'booking_id',
							String( parsed.booking_id )
						);
					}
					window.location.href = target.toString();
				};

				// チェックが入っていれば、今回の内容をお気に入りに登録する。
				// リダイレクトする場合は、POST が中断されないよう登録の完了を待つ。
				if ( favoriteOptIn && isLoggedIn ) {
					registerFavorite().finally( navigate );
				} else {
					navigate();
				}
			} )
			.catch( async ( error ) => {
				// 名簿へ保存する指定で予約だけが失敗した場合は、名簿を取り直して保存された人を選択済みにする。
				if ( payload.attendee_save_to_roster ) {
					attendee.selectAfterRefresh( payload.attendee_new_id );
					refetchAttendeeOptions();
				}
				// HTTP エラー（Response）・通信エラー・解析失敗のいずれでも、code / message を取り出す。
				const failure = await normalizeBookingError( error );

				// 決済プラグインの結果を payload にマージしていて、予約が作られなかった場合だけ、
				// 決済プラグインへ失敗を伝える（window.vkbmOnBookingFailed。仮押さえの取り消しに使われる）。
				// エラー表示を遅らせないよう、フックの完了は待たない（notifyBookingFailed() の説明を参照）。
				if ( paymentHookMerged && ! bookingCreated ) {
					notifyBookingFailed( payload, failure );
				}
				if ( failure.code?.startsWith( 'ticket_' ) ) {
					setTicketSubmitFailure( failure );
					ticketState.retry();
					window.dispatchEvent( new Event( 'vkbm-ticket-refresh' ) );
					setSubmitError( '' );
					return;
				}

				// 予約時の入力項目のエラー（確認画面を開いている間に設定が変わった場合など）は、該当の欄の直下に出す。
				if (
					failure.code === CUSTOM_FIELD_INVALID_CODE &&
					( await applyServerCustomFieldErrors( failure.fields ) )
				) {
					return;
				}
				if (
					attendeeRosterActive &&
					attendeeOptions?.same_time_enabled &&
					failure.code === 'attendee_not_found'
				) {
					attendee.showServerConflict( failure.message, true );
					// render() では await 後の更新がまとまらないため、再取得を先に開始してから待機フラグを立てる。
					refetchAttendeeOptions();
					setAttendeeNameError( '' );
					setAttendeeNotFoundRefresh( true );
					setAttendeeSubmitFallback(
						attendeeNameMode === 'disabled'
							? __(
									'Some items were not found. Please reload the page.',
									'vk-booking-manager'
							  )
							: failure.message
					);
					setSubmitError( '' );
					return;
				}

				// 「同じ日時の予約があります」は、エラーコード booking_time_conflict のときだけ表示する。
				// 409 はほかの理由（空き枠の変化・リソースタグの不一致・決済の二重使用など）でも返るため、
				// それ以外は REST のエラーメッセージをそのまま表示する。
				if ( isBookingTimeConflict( failure ) ) {
					setAttendeeNotFoundRefresh( false );
					if (
						attendeeRosterActive &&
						attendeeOptions?.same_time_enabled
					) {
						attendee.showServerConflict( failure.message );
						setAttendeeSubmitFallback(
							__(
								'A reservation for the same date and time already exists. Please change the date and time.',
								'vk-booking-manager'
							)
						);
						refetchAttendeeOptions();
						setSubmitError( '' );
						return;
					}
					setSubmitError(
						__(
							'A reservation for the same date and time already exists. Please change the date and time.',
							'vk-booking-manager'
						)
					);
					return;
				}

				// 仮予約データの有効期限切れなどで使えない場合は、読み込み処理の予備の文言（同じ msgid）を使い、
				// 予約ページからやり直すよう案内する（サーバーの「予約一時データが見つかりません。」は
				// 次の行動が分からないため）。
				if ( isDraftUnavailable( failure ) ) {
					setSubmitError(
						__(
							"Couldn't load temporary reservation data. Please try again from the reservation page.",
							'vk-booking-manager'
						)
					);
					return;
				}

				setSubmitError(
					resolveApiErrorMessage(
						failure,
						__(
							'Confirmation of reservation failed. Please try again later.',
							'vk-booking-manager'
						),
						canManageReservations,
						buildReservationModeUrl( 'bookings' )
					)
				);
			} )
			.finally( () => setSubmitting( false ) );
	};

	useEffect( () => {
		if ( ! success || redirectUrl ) {
			return;
		}

		if ( typeof window === 'undefined' ) {
			return;
		}

		const url = new URL( window.location.href );
		if ( ! url.searchParams.has( 'draft' ) ) {
			return;
		}

		url.searchParams.delete( 'draft' );
		window.history.replaceState( null, '', url.toString() );
	}, [ success, redirectUrl ] );

	// エラーと ARIA 属性の描画後に移す。同じエラーで再確定した場合も実行する。
	useEffect( () => {
		if ( customerNameFocusRequest > 0 ) {
			customerNameRef.current?.focus();
		}
	}, [ customerNameFocusRequest ] );

	// 名簿を取り直せなかったときだけ、従来の名前欄へエラーとフォーカスを移す。
	useEffect( () => {
		if ( ! attendeeNotFoundRefresh || attendeeRefreshing ) {
			return;
		}
		setAttendeeNotFoundRefresh( false );
		if ( ! attendeeRosterActive && attendeeNameMode !== 'disabled' ) {
			setAttendeeNameError(
				sprintf(
					__( 'Please enter %s.', 'vk-booking-manager' ),
					attendeeNameLabel
				)
			);
			window.setTimeout( () => attendeeNameRef.current?.focus(), 0 );
		}
	}, [
		attendeeNotFoundRefresh,
		attendeeRefreshing,
		attendeeRosterActive,
		attendeeNameMode,
		attendeeNameLabel,
	] );

	// 予約完了時に完了ブロックへフォーカスを移し、支援技術に完了を伝える。
	useEffect( () => {
		if ( success && ! redirectUrl ) {
			completeNoticeRef.current?.focus();
		}
	}, [ success, redirectUrl ] );

	// 確認メールを送ったら、送信後の画面へフォーカスを移して読み上げさせる。
	useEffect( () => {
		if ( guestSent ) {
			guestSentRef.current?.focus();
		}
	}, [ guestSent ] );

	// 「会員登録せずに予約する」で戻ったら、お客様情報欄のお名前欄へフォーカスを移す。
	useEffect( () => {
		if ( guestNameFocusRequest > 0 ) {
			guestNameRef.current?.focus();
		}
	}, [ guestNameFocusRequest ] );

	// 案内のログイン・新規登録を押したら、フォームが描画されてから最初の入力欄へフォーカスを移す。
	useEffect( () => {
		if ( ! authFocusPending || ! authFormHtml ) {
			return;
		}
		authFormContainerRef.current
			?.querySelector( 'input:not([type="hidden"])' )
			?.focus();
		setAuthFocusPending( false );
	}, [ authFocusPending, authFormHtml ] );

	// 送り直すときは、お客様情報欄が戻ってから、メールアドレス欄にフォーカスを移す。
	useEffect( () => {
		if ( guestEmailFocusRequest > 0 ) {
			guestEmailRef.current?.focus();
		}
	}, [ guestEmailFocusRequest ] );

	// 下書きの取得に失敗しても、通常画面と同じブランドとメニューで予約ページへ戻れるようにする。
	const shouldShowLogo =
		showProviderLogo &&
		typeof providerLogoUrl === 'string' &&
		providerLogoUrl.trim() !== '';
	const shouldShowName =
		showProviderName &&
		typeof providerName === 'string' &&
		providerName.trim() !== '';
	const shouldShowBrand = shouldShowLogo || shouldShowName;
	const brandLinkHref =
		typeof resolvedReservationPageUrl === 'string'
			? resolvedReservationPageUrl.trim()
			: '';
	const brandLogoAlt = getBrandLogoAlt( providerName, brandLinkHref );
	const reservationStartUrl =
		typeof window !== 'undefined'
			? buildReservationStartUrl( brandLinkHref, window.location.href )
			: '';
	const navAriaLabel = __(
		'Reservation block navigation',
		'vk-booking-manager'
	);
	const logoutHref = logoutUrl || buildLogoutFallbackUrl();
	const showSuccessMessage = success && ! redirectUrl;
	const navVariant =
		isLoggedIn && canManageReservations
			? 'staff'
			: isLoggedIn && ! canManageReservations && showSuccessMessage
			? 'return'
			: isLoggedIn && ! canManageReservations
			? 'member'
			: '';
	const navProps = navVariant
		? {
				isLodging: isLodgingReservation(),
				screen: 'booking-confirm',
				variant: navVariant,
				ariaLabel: navAriaLabel,
				staffDashboardHref: shiftDashboardUrl || '',
				staffSettingsHref: settingsUrl || '',
				logoutHref,
				onReturn: handleBackClick,
				returnLabel: __(
					'Back to the reservation page',
					'vk-booking-manager'
				),
				onBookings: handleBookingsClick,
				isBookingsActive: authMode === 'bookings',
				onProfile: handleProfileClick,
				isProfileActive: authMode === 'profile',
		  }
		: null;
	const reservationHeader = (
		<ReservationHeader
			showBrand={ shouldShowBrand }
			brandLinkHref={ brandLinkHref }
			showLogo={ shouldShowLogo }
			logoUrl={ providerLogoUrl }
			logoWidth={ providerLogoWidth }
			logoAlt={ brandLogoAlt }
			showName={ shouldShowName }
			brandName={ providerName }
			nav={ navProps }
		/>
	);

	// 未ログインのお客様には、受付方法（基本設定）が決まるまで読み込み中の表示を続ける。
	// 決まる前に会員向けの画面を見せてから、お客様情報欄へ切り替わるのを避けるため。
	const ticketState = useTicketStatus(
		Boolean( draft?.ticket_required ),
		draft?.menu_id,
		draft?.slot?.start_at?.slice( 0, 10 ),
		ticketMember?.id,
		! success &&
			isLoggedIn &&
			( ! canManageReservations || Boolean( ticketMember ) )
	);
	if ( loading || ( ! isLoggedIn && ! providerSettingsSettled ) ) {
		return (
			<div className="vkbm-confirm">
				<div className="vkbm-alert vkbm-alert__info" role="status">
					{ __(
						'Loading temporary reservation data…',
						'vk-booking-manager'
					) }
				</div>
			</div>
		);
	}

	if ( loadError ) {
		// 日本語の句点の後には空白を挟まず、英語の文間には空白を残す。
		const reselectMessage = loadErrorCode
			? [
					__(
						'The reservation you selected cannot be displayed in this browser.',
						'vk-booking-manager'
					),
					__(
						'You may have opened the link in a different browser, or the temporary reservation data may have expired.',
						'vk-booking-manager'
					),
					__(
						'Please select a date and time again.',
						'vk-booking-manager'
					),
			  ].reduce(
					( message, sentence ) =>
						`${ message }${
							/[。！？]$/.test( message ) ? '' : ' '
						}${ sentence }`
			  )
			: loadError;
		const loadErrorAlert = (
			<div
				className={ `vkbm-alert vkbm-alert__danger vkbm-confirm__load-error${
					loadErrorCode ? ' vkbm-alert--compact' : ''
				}` }
				role="alert"
			>
				{ reselectMessage }
			</div>
		);
		return (
			<div className="vkbm-confirm">
				{ reservationHeader }
				{ loadErrorCode && reservationStartUrl && (
					<div className="vkbm-confirm__load-error-recovery">
						{ loadErrorAlert }
						<div className="vkbm-buttons vkbm-buttons__center">
							<a
								className="vkbm-button vkbm-button__md vkbm-button__primary"
								href={ reservationStartUrl }
							>
								{ __(
									'Back to the reservation page',
									'vk-booking-manager'
								) }
							</a>
						</div>
					</div>
				) }
				{ ( ! loadErrorCode || ! reservationStartUrl ) &&
					loadErrorAlert }
				{ /* 設定を取得済みのときだけ出す（未取得なら model が null で何も出ない）。 */ }
				<ReservationFooter
					model={ buildFooterModel( footerSettings ) }
				/>
			</div>
		);
	}

	if ( ! draft ) {
		return null;
	}

	// 仮予約は「見出し＋案内文」、即時確定は従来どおり見出しのみ（本文なし）。
	const isPendingComplete = createdStatus === 'pending';
	const completeTitle = isPendingComplete
		? __( 'Your reservation request is complete', 'vk-booking-manager' )
		: successMessage;
	const completeMessage = isPendingComplete
		? pendingCompleteMessage ||
		  __(
				'We will check the details and email you once your reservation is confirmed. Please wait for that email. You can close this page.',
				'vk-booking-manager'
		  )
		: '';

	const menuName =
		draft.menu_label ||
		menu?.title?.rendered ||
		menu?.title ||
		menu?.name ||
		String( draft.menu_id );

	const staffName =
		draft.staff_label ||
		draft.slot?.staff_label ||
		draft.slot?.staff?.name ||
		staff?.title?.rendered ||
		staff?.title ||
		staff?.name ||
		noNominationLabel;

	// 予約の完了後、または確認メールの送信後は、入力欄を読み取り専用にする。
	const isFormLocked = showSuccessMessage || Boolean( guestSent );

	const renderCustomerAddressField = ( inGroup = false ) => {
		if (
			! isLodgingDraft ||
			guestSent ||
			! ( isLoggedIn || showGuestForm )
		) {
			return null;
		}
		return (
			<CustomerAddressField
				value={ customerAddress }
				required={ addressRequired }
				readOnly={ isFormLocked }
				error={ addressError }
				inputRef={ addressRef }
				inGroup={ inGroup }
				isOwnBooking={ isLoggedIn && ! canManageReservations }
				onChange={ ( value ) => {
					setCustomerAddress( value );
					setAddressError( '' );
				} }
			/>
		);
	};

	const renderMemoField = () => {
		// バックエンド (Booking_Draft_Controller::resolve_memo_max_length) と
		// 揃えた上限値を `window.vkbmReservationConfig.memoMaxLength` から受け取る。
		// フィルタ vkbm_draft_memo_max_length を反映した値が入っている。
		// 設定が拾えない場面では maxLength を付けない（バックエンド側で確実に
		// 切り詰めるため UX 上の影響は許容範囲）。
		const memoMaxLength =
			typeof window !== 'undefined' &&
			window.vkbmReservationConfig &&
			Number.isInteger( window.vkbmReservationConfig.memoMaxLength ) &&
			window.vkbmReservationConfig.memoMaxLength > 0
				? window.vkbmReservationConfig.memoMaxLength
				: undefined;

		const commonTextarea = (
			<textarea
				id="vkbm-confirm-memo"
				value={ memo }
				onChange={ ( event ) => setMemo( event.target.value ) }
				maxLength={ memoMaxLength }
			/>
		);

		if ( ! isFormLocked ) {
			return commonTextarea;
		}

		return (
			<textarea
				id="vkbm-confirm-memo"
				value={ memo }
				readOnly
				placeholder={ __( 'No entry', 'vk-booking-manager' ) }
			/>
		);
	};

	const renderAttendeeNameField = () => {
		if ( attendeeNameMode === 'disabled' ) {
			return null;
		}
		const required =
			attendeeNameMode === 'required' && ! canManageReservations;
		const errorId = 'vkbm-confirm-attendee-name-error';
		return (
			<div className="vkbm-confirm__form">
				<label htmlFor="vkbm-confirm-attendee-name">
					<RequiredLabelText
						label={ attendeeNameLabel }
						required={ required }
					/>
				</label>
				<input
					ref={ attendeeNameRef }
					type="text"
					id="vkbm-confirm-attendee-name"
					value={ attendeeName }
					onChange={ ( event ) => {
						setAttendeeName( event.target.value );
						setAttendeeNameError( '' );
						setAttendeeSubmitFallback( '' );
					} }
					maxLength={ 200 }
					autoComplete="off"
					required={ required }
					aria-required={ required }
					aria-invalid={ Boolean( attendeeNameError ) }
					aria-describedby={ attendeeNameError ? errorId : undefined }
					readOnly={ isFormLocked }
					placeholder={
						isFormLocked
							? __( 'No entry', 'vk-booking-manager' )
							: undefined
					}
				/>
				{ attendeeNameError && (
					<p
						id={ errorId }
						className="vkbm-alert vkbm-alert__danger"
						role="alert"
					>
						{ attendeeNameError }
					</p>
				) }
			</div>
		);
	};

	// 選択肢の取得が終わるまで、選択欄と同じくらいの高さを確保して入れ替わりを目立たせない。
	// 読み上げへの通知は renderAttendeeStatus の1つの要素にまとめるため、ここには role を付けない。
	const renderAttendeeLoading = () => (
		<p className="vkbm-confirm__attendee-loading">
			{ __( 'Loading…', 'vk-booking-manager' ) }
		</p>
	);

	// 読み上げ用の状態通知。要素は常に置き、中の文言だけを切り替える。
	const renderAttendeeStatus = () => (
		<p className="vkbm-confirm__attendee-status" role="status">
			{ attendeeStale ? __( 'Loading…', 'vk-booking-manager' ) : '' }
		</p>
	);

	const renderAttendeeSelector = () => (
		<AttendeeSelector
			options={ attendeeOptions }
			state={ {
				...attendee,
				selectOption: ( id ) => {
					setAttendeeSubmitFallback( '' );
					attendee.selectOption( id );
				},
				changeManual: ( key, value ) => {
					setAttendeeSubmitFallback( '' );
					attendee.changeManual( key, value );
				},
			} }
			nameLabel={ attendeeNameLabel }
			isProxy={ canManageReservations }
			readOnly={ showSuccessMessage }
			profileUrl={ buildReservationModeUrl( 'profile' ) }
			guests={ Math.max( 1, Math.floor( Number( draft?.guests ) || 1 ) ) }
		/>
	);

	// 予約時に入力する情報（予約者の連絡先 → ご利用になる方 → 予約時の入力項目 → ご要望・備考）を 1 つの箱にまとめる（#1173）。
	// 枠線・背景はこの箱にだけ付け、ゲスト・会員・代理予約のどの場合も同じ箱にする。見出しは付けない。
	const renderInputsBox = () => (
		<div className="vkbm-confirm__inputs">
			{ /* 1. 予約者の連絡先（ゲスト予約） */ }
			{ showGuestForm && ! guestSent && (
				<GuestContactFields
					phoneRequired={ phoneRequired }
					emailVerificationRequired={ guestEmailVerificationRequired }
					addressField={ renderCustomerAddressField( true ) }
					values={ guestContact }
					errors={ guestErrors }
					inputRefs={ {
						name: guestNameRef,
						email: guestEmailRef,
						phone: guestPhoneRef,
					} }
					honeypot={ guestHoneypot }
					onChange={ handleGuestContactChange }
					onHoneypotChange={ setGuestHoneypot }
				/>
			) }
			{ /* 1. 予約者の連絡先（代理予約。お客様の選択を含む） */ }
			{ canManageReservations && (
				<div className="vkbm-confirm__admin-fields">
					{ draft?.ticket_required && ! success && (
						<TicketMemberPicker
							menuId={ draft.menu_id }
							date={ (
								draft.slot?.start_at ||
								draft.start_at ||
								''
							).slice( 0, 10 ) }
							onSelect={ ( member ) => {
								setTicketMember( member );
								if ( member ) {
									setCustomerName( member.label );
									setCustomerPhone( member.phone );
								}
							} }
						/>
					) }
					<div className="vkbm-confirm__admin-field">
						<label htmlFor="vkbm-confirm-customer-name">
							{ __(
								'Reserved name (required)',
								'vk-booking-manager'
							) }
						</label>
						<input
							type="text"
							id="vkbm-confirm-customer-name"
							ref={ customerNameRef }
							required
							aria-required="true"
							aria-invalid={
								customerNameError ? 'true' : undefined
							}
							aria-describedby={
								customerNameError
									? 'vkbm-confirm-customer-name-error vkbm-confirm-customer-name-help'
									: 'vkbm-confirm-customer-name-help'
							}
							value={ customerName }
							onChange={ ( event ) => {
								setCustomerName( event.target.value );
								setCustomerNameError( '' );
							} }
							placeholder={ __(
								'Please enter customer name.',
								'vk-booking-manager'
							) }
						/>
						{ customerNameError && (
							<div
								id="vkbm-confirm-customer-name-error"
								className="vkbm-alert vkbm-alert__danger vkbm-alert--compact"
								role="alert"
							>
								{ customerNameError }
							</div>
						) }
						<p
							id="vkbm-confirm-customer-name-help"
							className="vkbm-confirm__admin-field-help"
						>
							{ __(
								'If the customer name is unknown, enter "Unknown" or a similar placeholder.',
								'vk-booking-manager'
							) }
						</p>
					</div>
					<div className="vkbm-confirm__admin-field">
						<label htmlFor="vkbm-confirm-customer-phone">
							{ __( 'Telephone number', 'vk-booking-manager' ) }
						</label>
						<input
							type="tel"
							id="vkbm-confirm-customer-phone"
							value={ customerPhone }
							onChange={ ( event ) =>
								setCustomerPhone( event.target.value )
							}
							placeholder={ __(
								'Please enter your contact phone number.',
								'vk-booking-manager'
							) }
						/>
					</div>
					{ renderCustomerAddressField( true ) }
					{ attendeeStale && attendeeRosterActive && (
						<div className="vkbm-confirm__admin-field">
							{ renderAttendeeLoading() }
						</div>
					) }
					{ ! attendeeStale && attendeeRosterActive && (
						<div className="vkbm-confirm__admin-field">
							{ renderAttendeeSelector() }
						</div>
					) }
				</div>
			) }
			{ /* 1. 予約者の連絡先（会員予約は住所欄だけ。氏名などはプロフィールから入る） */ }
			{ ! showGuestForm &&
				! canManageReservations &&
				renderCustomerAddressField() }
			{ /* 2. ご利用になる方 */ }
			{ attendeeLoading && renderAttendeeLoading() }
			{ ! attendeeLoading &&
				( attendeeRosterActive
					? ! canManageReservations && renderAttendeeSelector()
					: renderAttendeeNameField() ) }
			{ renderAttendeeStatus() }
			{ /* 3. 予約時の入力項目 */ }
			<BookingCustomFields
				definitions={ applicableCustomFieldDefinitions }
				values={ customFieldValues }
				errors={ customFieldErrors }
				enforceRequired={ ! canManageReservations }
				readOnly={ isFormLocked }
				focusRequest={ customFieldFocusRequest }
				onChange={ ( id, value ) => {
					setCustomFieldValues( ( current ) => ( {
						...current,
						[ id ]: value,
					} ) );
					setCustomFieldErrors( ( current ) => ( {
						...current,
						[ id ]: '',
					} ) );
				} }
			/>
			{ /* 4. ご要望・備考 */ }
			<div className="vkbm-confirm__form">
				<label htmlFor="vkbm-confirm-memo">
					{ __( 'Requests/Notes', 'vk-booking-manager' ) }
				</label>
				{ renderMemoField() }
			</div>
			{ /* スタッフだけが使う欄（決済方法・管理用メモ）は、お客様から聞く欄の後に置く */ }
			{ canManageReservations && (
				<div className="vkbm-confirm__admin-staff-fields">
					{ window.vkbmPaymentConfig?.payment_enabled &&
						! draft?.price_hidden && (
							<div className="vkbm-confirm__admin-field">
								<span id="vkbm-payment-method-label">
									{ __(
										'Payment method',
										'vk-booking-manager'
									) }
								</span>
								<div
									className="vkbm-confirm__payment-method-options"
									role="radiogroup"
									aria-labelledby="vkbm-payment-method-label"
								>
									<label htmlFor="vkbm-payment-method-onsite">
										<input
											type="radio"
											id="vkbm-payment-method-onsite"
											name="vkbm-payment-method"
											value="onsite"
											checked={
												paymentMethod === 'onsite'
											}
											onChange={ () =>
												setPaymentMethod( 'onsite' )
											}
										/>
										{ __(
											'On-site payment',
											'vk-booking-manager'
										) }
									</label>
									<label htmlFor="vkbm-payment-method-card">
										<input
											type="radio"
											id="vkbm-payment-method-card"
											name="vkbm-payment-method"
											value="card"
											checked={ paymentMethod === 'card' }
											onChange={ () =>
												setPaymentMethod( 'card' )
											}
										/>
										{ __(
											'Card payment (Stripe)',
											'vk-booking-manager'
										) }
									</label>
								</div>
							</div>
						) }
					<div className="vkbm-confirm__admin-field">
						<label htmlFor="vkbm-confirm-provider-note">
							{ __( 'Management memo', 'vk-booking-manager' ) }
						</label>
						<textarea
							id="vkbm-confirm-provider-note"
							value={ providerNote }
							onChange={ ( event ) =>
								setProviderNote( event.target.value )
							}
						/>
					</div>
				</div>
			) }
		</div>
	);

	const renderAgreements = () => {
		if ( isFormLocked || canManageReservations ) {
			return null;
		}

		const cancellationPolicyText =
			typeof providerCancellationPolicy === 'string' &&
			providerCancellationPolicy.trim() !== ''
				? providerCancellationPolicy
				: '';
		const termsOfServiceText =
			typeof providerTermsOfService === 'string' &&
			providerTermsOfService.trim() !== ''
				? providerTermsOfService
				: '';

		// 決済プラグインが有効なときは、案内文が空でも決済方法の選択肢を出すためブロックを表示する。
		// 会員登録せずに予約する場合、決済はまだ使えない（決済プラグインの対応時に決める）ため選択肢を出さない。
		const isPaymentEnabled =
			! draft?.price_hidden &&
			! showGuestForm &&
			Boolean( window.vkbmPaymentConfig?.payment_enabled );

		const hasAgreements = Boolean(
			cancellationPolicyText ||
				termsOfServiceText ||
				paymentMethodText ||
				isPaymentEnabled
		);

		return (
			<>
				{ hasAgreements && (
					<div className="vkbm-agreements">
						{ cancellationPolicyText && (
							<div className="vkbm-agreement">
								<h3 className="vkbm-agreement__title">
									{ __(
										'Cancellation policy',
										'vk-booking-manager'
									) }
								</h3>
								<div className="vkbm-agreement__body vkbm-agreement__body--full">
									{ cancellationPolicyText }
								</div>
								<div className="vkbm-agreement__check">
									<input
										type="checkbox"
										checked={ agreeCancellationPolicy }
										onChange={ ( event ) =>
											setAgreeCancellationPolicy(
												event.target.checked
											)
										}
										id="vkbm-confirm-cancellation-policy"
									/>
									<label htmlFor="vkbm-confirm-cancellation-policy">
										{ __(
											'I agree to the cancellation policy',
											'vk-booking-manager'
										) }
									</label>
								</div>
							</div>
						) }

						{ termsOfServiceText && (
							<div className="vkbm-agreement">
								<h3 className="vkbm-agreement__title">
									{ __(
										'System Terms of Use',
										'vk-booking-manager'
									) }
								</h3>
								<div className="vkbm-agreement__body vkbm-agreement__body--scroll">
									{ termsOfServiceText }
								</div>
								<div className="vkbm-agreement__check">
									<input
										type="checkbox"
										checked={ agreeTermsOfService }
										onChange={ ( event ) =>
											setAgreeTermsOfService(
												event.target.checked
											)
										}
										id="vkbm-confirm-terms"
									/>
									<label htmlFor="vkbm-confirm-terms">
										{ termsLabel }
									</label>
								</div>
							</div>
						) }
						{ /* 決済方法: 見出し → 選択肢（決済プラグイン有効時のみ） → 事業者の案内文（入力時のみ）の順に並べる。 */ }
						{ ( paymentMethodText || isPaymentEnabled ) && (
							<div className="vkbm-agreement">
								<h3
									id="vkbm-payment-method-guest-label"
									className="vkbm-agreement__title"
								>
									{ __(
										'Payment method',
										'vk-booking-manager'
									) }
								</h3>
								{ isPaymentEnabled && (
									<div
										className="vkbm-confirm__payment-method-options"
										role="radiogroup"
										aria-labelledby="vkbm-payment-method-guest-label"
										// 案内文があるときだけ説明として関連付ける（空なら属性自体を出さない）。
										aria-describedby={
											paymentMethodText
												? 'vkbm-payment-method-guest-description'
												: undefined
										}
									>
										<label htmlFor="vkbm-payment-method-guest-onsite">
											<input
												type="radio"
												id="vkbm-payment-method-guest-onsite"
												name="vkbm-payment-method-guest"
												value="onsite"
												checked={
													paymentMethod === 'onsite'
												}
												onChange={ () =>
													setPaymentMethod( 'onsite' )
												}
											/>
											{ __(
												'On-site payment',
												'vk-booking-manager'
											) }
										</label>
										<label htmlFor="vkbm-payment-method-guest-card">
											<input
												type="radio"
												id="vkbm-payment-method-guest-card"
												name="vkbm-payment-method-guest"
												value="card"
												checked={
													paymentMethod === 'card'
												}
												onChange={ () =>
													setPaymentMethod( 'card' )
												}
											/>
											{ __(
												'Card payment (Stripe)',
												'vk-booking-manager'
											) }
										</label>
									</div>
								) }
								{ /* 案内文は選択中の決済方法にかかわらず常に表示する。 */ }
								{ paymentMethodText && (
									<div
										id="vkbm-payment-method-guest-description"
										className="vkbm-agreement__body"
									>
										{ paymentMethodText }
									</div>
								) }
							</div>
						) }
					</div>
				) }

				{ /* キャンセルポリシー本文が表示されているのに「ご確認ください」と重ねて出さないよう、どちらの本文も無いときだけ出す（#1145）。 */ }
				{ ! cancellationPolicyText &&
					! termsOfServiceText &&
					policyText && (
						<p className="vkbm-confirm__policy">{ policyText }</p>
					) }

				{ /* ログインユーザーには、今回の内容を「いつもの」として登録するチェックを表示する。 */ }
				{ isLoggedIn && Number( draft?.menu_id ) > 0 && (
					<div className="vkbm-agreement__check vkbm-favorites__optin">
						<input
							type="checkbox"
							checked={ favoriteOptIn }
							onChange={ ( event ) =>
								setFavoriteOptIn( event.target.checked )
							}
							id="vkbm-confirm-favorite-optin"
						/>
						<label htmlFor="vkbm-confirm-favorite-optin">
							{ __(
								'Save these details so you can quickly book the same thing again next time (add to favorites)',
								'vk-booking-manager'
							) }
						</label>
					</div>
				) }
			</>
		);
	};

	const cancellationPolicyRequired =
		typeof providerCancellationPolicy === 'string' &&
		providerCancellationPolicy.trim() !== '';
	const termsOfServiceRequired =
		typeof providerTermsOfService === 'string' &&
		providerTermsOfService.trim() !== '';
	const paymentMethodText =
		typeof providerPaymentMethod === 'string' &&
		providerPaymentMethod.trim() !== ''
			? providerPaymentMethod
			: '';

	const canSubmit =
		( ! draft?.ticket_required ||
			( ! ticketState.loading &&
				! ticketState.error &&
				( ! canManageReservations || ticketMember ) ) ) &&
		( ! draft?.lodging || providerSettingsSettled ) &&
		( isLoggedIn || showGuestForm ) &&
		! guestSent &&
		! attendeeStale &&
		! submitting &&
		( canManageReservations ||
			! cancellationPolicyRequired ||
			agreeCancellationPolicy ) &&
		( canManageReservations ||
			! termsOfServiceRequired ||
			agreeTermsOfService );

	const datetimeParts = formatBookingDateTimeParts(
		draft?.slot?.start_at || '',
		draft?.slot?.service_end_at || draft?.slot?.end_at || '',
		timezone
	);

	const hasGuestTiers =
		Array.isArray( draft?.guest_tiers ) && draft.guest_tiers.length > 0;
	// 料金の単位が「1ツアーあたり」の予約か。区分があっても、基本料金の行（ツアー料金）を出す（#1003）。
	const isPerBookingDraft = draft?.price_unit === 'per_booking';

	// 宿泊（泊単位のプラン）の下書きか。サーバーが検証した泊の情報（draft.lodging）の有無で判定する。
	// チェックイン／チェックアウトの日時・泊数・金額はサーバーの計算値をそのまま表示する。
	const isLodgingDraft = Boolean( draft?.lodging );
	const lodgingCheckIn = isLodgingDraft
		? formatBookingDateTimeParts(
				draft?.slot?.start_at || '',
				'',
				timezone
		  )
		: null;
	const lodgingCheckOut = isLodgingDraft
		? formatBookingDateTimeParts( draft?.slot?.end_at || '', '', timezone )
		: null;

	// 最小催行人数（グループ開催型）が設定された枠で、今回の予約を反映しても催行人数に満たない場合だけ
	// 「開催されない可能性がある」旨を注記する。催行確定済み（充足済み）の枠では表示しない。
	// 既存予約の合計人数（slot.booked_guests）に今回予約分（draft.guests）を加えて未達かを判定する。
	const minCapacityForSlot = Math.max(
		0,
		Number( draft?.slot?.min_capacity ) || 0
	);
	const bookedGuestsForSlot = Math.max(
		0,
		Number( draft?.slot?.booked_guests ) || 0
	);
	const draftGuestsForSlot = Math.max( 0, Number( draft?.guests ) || 0 );
	const showMinCapacityNote =
		minCapacityForSlot > 0 &&
		bookedGuestsForSlot + draftGuestsForSlot < minCapacityForSlot;

	const reselectUrl = draft
		? buildDatetimeReselectUrl( window.location.href, draft, draftToken )
		: '';

	return (
		<div className="vkbm-confirm">
			{ reservationHeader }
			{ isLoggedIn && authMode === 'profile' && (
				<div className="vkbm-confirm__auth-panel">
					{ authLoading && (
						<p
							className="vkbm-alert vkbm-alert__info vkbm-confirm__auth-loading"
							role="status"
						>
							{ __( 'Loading form…', 'vk-booking-manager' ) }
						</p>
					) }
					{ authError && (
						<p
							className="vkbm-alert vkbm-alert__danger vkbm-confirm__auth-error"
							role="alert"
						>
							{ authError }
						</p>
					) }
					{ authFormHtml && (
						<div
							ref={ authFormContainerRef }
							className="vkbm-confirm__auth-form"
							dangerouslySetInnerHTML={ {
								__html: authFormHtml,
							} }
						/>
					) }
				</div>
			) }
			{ isLoggedIn && authMode === 'bookings' && (
				<div className="vkbm-confirm__auth-panel" tabIndex={ -1 }>
					<MyTickets
						enabled={
							! canManageReservations &&
							Boolean(
								window.vkbmReservationConfig?.hasTicketTypes
							)
						}
					/>
					{ bookingsLoading && (
						<p
							className="vkbm-alert vkbm-alert__info vkbm-confirm__auth-loading"
							role="status"
						>
							{ __( 'Loading…', 'vk-booking-manager' ) }
						</p>
					) }
					{ bookingsError && (
						<p
							className="vkbm-alert vkbm-alert__danger vkbm-confirm__auth-error"
							role="alert"
						>
							{ bookingsError }
						</p>
					) }
					{ ! bookingsLoading &&
						! bookingsError &&
						bookings.length === 0 && (
							<p
								className="vkbm-alert vkbm-alert__info vkbm-confirm__auth-loading"
								role="status"
							>
								{ __(
									'There are no reservations to display.',
									'vk-booking-manager'
								) }
							</p>
						) }
					{ bookings.length > 0 && (
						<div className="vkbm-confirm">
							{ bookings.map( ( booking ) => {
								const bookingDatetimeParts =
									formatBookingDateTimeParts(
										booking?.start_at || '',
										booking?.end_at || '',
										timezone
									);
								// 泊の予約は、チェックイン／チェックアウトの日時を2行で表示する。
								const isStay = isStayBooking( booking );
								const checkInParts = isStay
									? formatBookingDateTimeParts(
											booking?.start_at || '',
											'',
											timezone
									  )
									: null;
								const checkOutParts = isStay
									? formatBookingDateTimeParts(
											booking?.end_at || '',
											'',
											timezone
									  )
									: null;
								const statusKey = String(
									booking?.status || ''
								).trim();
								const isCancelled =
									statusKey.toLowerCase() === 'cancelled';
								return (
									<div
										className={ [
											'vkbm-confirm__summary',
											isCancelled &&
												'vkbm-confirm__summary--cancelled',
										]
											.filter( Boolean )
											.join( ' ' ) }
										key={
											booking?.id ||
											bookingDatetimeParts.date
										}
									>
										{ ( bookingDatetimeParts.date ||
											bookingDatetimeParts.time ) && (
											<div className="vkbm-confirm__summary-title">
												<div
													className="vkbm-confirm__datetime"
													aria-label={ __(
														'Reservation date and time',
														'vk-booking-manager'
													) }
												>
													{ isCancelled && (
														<span className="vkbm-confirm__status vkbm-confirm__status--cancelled">
															{ __(
																'Cancelled',
																'vk-booking-manager'
															) }
														</span>
													) }
													{ isStay && (
														<BookingStayDatetime
															checkIn={ `${ checkInParts.date } ${ checkInParts.time }`.trim() }
															checkOut={ `${ checkOutParts.date } ${ checkOutParts.time }`.trim() }
														/>
													) }
													{ ! isStay &&
														bookingDatetimeParts.date && (
															<span className="vkbm-confirm__date">
																{
																	bookingDatetimeParts.date
																}
															</span>
														) }
													{ ! isStay &&
														bookingDatetimeParts.time && (
															<span className="vkbm-confirm__time">
																{ bookingDatetimeParts.date
																	? ' '
																	: '' }
																{
																	bookingDatetimeParts.time
																}
															</span>
														) }
												</div>
												{ booking?.can_cancel && (
													<button
														type="button"
														className="vkbm-button vkbm-button__sm vkbm-button__secondary vkbm-confirm__cancel-button"
														onClick={ () =>
															handleCancelBooking(
																booking?.id
															)
														}
														disabled={
															cancellingBookingId ===
															Number(
																booking?.id
															)
														}
													>
														{ cancellingBookingId ===
														Number( booking?.id )
															? __(
																	'Processing…',
																	'vk-booking-manager'
															  )
															: __(
																	'Cancel',
																	'vk-booking-manager'
															  ) }
													</button>
												) }
											</div>
										) }
										<BookingSummaryItems
											booking={ booking }
											menuLabel={ menuLabel }
											resourceLabel={
												resourceLabelSingular
											}
											otherConditionsLabel={
												otherConditionsLabel
											}
											guestsCountLabel={
												menuGuestsCountLabel
											}
											guestsUnitLabel={
												menuGuestsUnitLabel
											}
											emptyValue="—"
											currencySymbol={
												currencySymbol.trim() !== ''
													? currencySymbol
													: null
											}
										/>
									</div>
								);
							} ) }
						</div>
					) }
				</div>
			) }

			{ authMode !== 'bookings' && (
				<>
					<div className="vkbm-confirm__summary">
						{ isLodgingDraft ? (
							<Suspense
								fallback={
									<p
										className="vkbm-alert vkbm-alert__info"
										role="status"
									>
										{ __(
											'Loading…',
											'vk-booking-manager'
										) }
									</p>
								}
							>
								<LodgingConfirmSummary
									menuName={ menuName }
									menuLabel={ menuLabel }
									roomLabel={ resourceLabelSingular }
									roomName={ staffName }
									checkIn={ lodgingCheckIn }
									checkOut={ lodgingCheckOut }
									estimatedCheckInTime={
										draft.lodging.estimated_check_in_time
									}
									nights={
										Number( draft.lodging.nights ) || 0
									}
									guestsLabel={ menuGuestsCountLabel }
									guestsText={ formatGuestsCount(
										Number( draft.guests ),
										menuGuestsUnitLabel
									) }
									pricePerNightText={
										draft.lodging.price_per_night ===
											undefined ||
										draft.lodging.price_per_night ===
											null ||
										draft.lodging.price_per_night === ''
											? ''
											: formatCurrency(
													Number(
														draft.lodging
															.price_per_night
													) || 0,
													currencySymbol.trim() !== ''
														? currencySymbol
														: null
											  )
									}
									nightBreakdown={
										draft.lodging.night_breakdown
									}
									nightRates={ draft.lodging.night_rates }
									isRateTiersEnabled={
										draft.lodging.rate_tiers_enabled ===
										true
									}
									guestsUnitLabel={ menuGuestsUnitLabel }
									locale={ userBootstrap?.locale }
									currencySymbol={
										currencySymbol.trim() !== ''
											? currencySymbol
											: null
									}
									totalText={
										pricingSummary.totalLabel ||
										pricingSummary.baseLabel
									}
								/>
							</Suspense>
						) : (
							<>
								{ ( datetimeParts.date ||
									datetimeParts.time ) && (
									<div className="vkbm-confirm__summary-title">
										<div
											className="vkbm-confirm__datetime"
											aria-label={ __(
												'Reservation date and time',
												'vk-booking-manager'
											) }
										>
											{ datetimeParts.date && (
												<span className="vkbm-confirm__date">
													{ datetimeParts.date }
												</span>
											) }
											{ datetimeParts.time && (
												<span className="vkbm-confirm__time">
													{ datetimeParts.date
														? ' '
														: '' }
													{ datetimeParts.time }
												</span>
											) }
										</div>
									</div>
								) }
								<SummaryRow
									label={ getMenuHeading( menuLabel ) }
									value={ menuName }
								/>
								{ /* 料金区分メニュー: 区分ごとに「区分名（単価 × 人数）」と小計を表示する（0名の区分は省略）。 */ }
								{ hasGuestTiers ? (
									<>
										{ ! draft?.price_hidden &&
											pricingSummary.tierRows.map(
												( tierRow, index ) => (
													<SummaryRow
														key={ index }
														label={
															// #503: 「（単価 × 人数）」の括弧の途中で改行させない（予約画面と同じ）。
															<PricingRowLabel
																label={
																	tierRow.label
																}
																labelParts={
																	tierRow.labelParts
																}
															/>
														}
														value={ tierRow.value }
													/>
												)
											) }
										<SummaryRow
											label={ menuGuestsCountLabel }
											value={
												isPerBookingDraft
													? buildGuestCompositionText(
															{
																guests: Number(
																	draft.guests
																),
																tiers: draft.guest_tiers,
																guestsUnitLabel:
																	menuGuestsUnitLabel,
															}
													  )
													: formatGuestsCount(
															Number(
																draft.guests
															),
															menuGuestsUnitLabel
													  )
											}
										/>
									</>
								) : (
									Number( draft?.guests ) > 1 && (
										<SummaryRow
											label={ menuGuestsCountLabel }
											value={ formatGuestsCount(
												Number( draft.guests ),
												menuGuestsUnitLabel
											) }
										/>
									)
								) }
								{ nominationEnabledForMenu && (
									<SummaryRow
										label={ resourceLabelSingular }
										value={ staffName }
									/>
								) }
								{ /* 基本料金は指名機能の ON/OFF に関わらず常に表示する（#247）。ただし料金区分メニューでは区分ごとの小計が上に表示され、この行は常に0円で冗長になるため非表示にする（#338）。 */ }
								{ ! draft?.price_hidden &&
									( ! hasGuestTiers ||
										isPerBookingDraft ) && (
										<SummaryRow
											label={
												// #503: 「（単価 × 人数）」の括弧の途中で改行させない（予約画面と同じ）。
												<PricingRowLabel
													label={
														pricingSummary.baseRowLabel
													}
													labelParts={
														pricingSummary.baseRowLabelParts
													}
												/>
											}
											value={ pricingSummary.baseLabel }
										/>
									) }
								{ /* 1ツアーあたりで規定人数を超えた分の追加料金は、超過した人がいる区分ごとに別の行で出す（#1003）。 */ }
								{ ! draft?.price_hidden &&
									pricingSummary.extraGuestRows.map(
										( extraRow, index ) => (
											<SummaryRow
												key={ `extra-guest-${ index }` }
												label={
													<PricingRowLabel
														label={ extraRow.label }
														labelParts={
															extraRow.labelParts
														}
													/>
												}
												value={ extraRow.value }
											/>
										)
									) }
								{ /* 指名料はこのメニューで指名機能 ON のときのみ表示する（#391）。 */ }
								{ ! draft?.price_hidden &&
									nominationEnabledForMenu && (
										<SummaryRow
											label={ nominationFeeLabel }
											value={
												pricingSummary.nominationLabel ||
												formatCurrency(
													0,
													currencySymbol.trim() !== ''
														? currencySymbol
														: null
												)
											}
										/>
									) }
								{ /* 貸し切り料金行（#305）。確認画面の draft は読み込み時に確定し以降変化しないため、他の行と同様に条件描画のみ（live region 不要）。 */ }
								{ ! draft?.price_hidden &&
									Boolean( draft?.user_exclusive ) &&
									( Number( draft?.exclusive_fee ) > 0 ? (
										<SummaryRow
											label={ __(
												'Private booking fee',
												'vk-booking-manager'
											) }
											value={
												typeof draft?.exclusive_fee_formatted ===
													'string' &&
												draft.exclusive_fee_formatted.trim() !==
													''
													? draft.exclusive_fee_formatted
													: formatCurrency(
															Number(
																draft.exclusive_fee
															) || 0,
															currencySymbol.trim() !==
																''
																? currencySymbol
																: null
													  )
											}
										/>
									) : (
										<SummaryRow
											label={ __(
												'Private booking',
												'vk-booking-manager'
											) }
											value={ __(
												'Private (exclusive use of this slot)',
												'vk-booking-manager'
											) }
										/>
									) ) }
								{ /* 合計も指名機能の ON/OFF に関わらず常に表示する（#247）。 */ }
								{ ! draft?.price_hidden && (
									<SummaryRow
										label={ __(
											'Total basic fee',
											'vk-booking-manager'
										) }
										value={
											pricingSummary.totalLabel ||
											pricingSummary.baseLabel
										}
										valueClassName="vkbm-confirm__summary-item-value--price"
									/>
								) }
								{ draft?.ticket_required && success && (
									<TicketSummary
										{ ...( consumedTicket || {} ) }
									/>
								) }
							</>
						) }
					</div>

					{ ! isLoggedIn && ! showGuestForm && (
						<div className="vkbm-confirm__auth">
							<p className="vkbm-confirm__auth-label">
								{ draft?.ticket_required ? (
									<TicketLoginPrompt />
								) : isGuestBookingAvailable ? (
									__(
										'Members can log in to make a reservation.',
										'vk-booking-manager'
									)
								) : (
									__(
										'You must log in to confirm your reservation.',
										'vk-booking-manager'
									)
								) }
							</p>
							<div className="vkbm-buttons vkbm-buttons__center">
								<button
									type="button"
									className={ [
										'vkbm-button',
										'vkbm-button__primary',
										authMode === 'login' && 'is-active',
									]
										.filter( Boolean )
										.join( ' ' ) }
									onClick={ () => toggleAuthMode( 'login' ) }
								>
									{ __( 'Log in', 'vk-booking-manager' ) }
								</button>
								{ /* ユーザー登録を受け付けていないときは [新規登録] を出さない（#1121。ヘッダーナビと同じ値を見る）。 */ }
								{ guestCanRegister && (
									<button
										type="button"
										className={ [
											'vkbm-button',
											'vkbm-button-outline',
											'vkbm-button-outline__primary',
											authMode === 'register' &&
												'is-active',
										]
											.filter( Boolean )
											.join( ' ' ) }
										onClick={ () =>
											toggleAuthMode( 'register' )
										}
									>
										{ __(
											'Sign up',
											'vk-booking-manager'
										) }
									</button>
								) }
							</div>
							{ /* 「どちらでも」のときは、会員登録せずに予約する入力欄へ戻る導線を 1 つ置く（入力途中の内容は消えない）。 */ }
							{ isGuestBookingAvailable && (
								<GuestBackButton
									onClick={ () => {
										toggleAuthMode( authMode );
										setGuestNameFocusRequest(
											( request ) => request + 1
										);
									} }
								/>
							) }
							{ authMode && (
								<div className="vkbm-confirm__auth-panel">
									{ authLoading && (
										<p
											className="vkbm-alert vkbm-alert__info vkbm-confirm__auth-loading"
											role="status"
										>
											{ __(
												'Loading form…',
												'vk-booking-manager'
											) }
										</p>
									) }
									{ authError && (
										<p
											className="vkbm-alert vkbm-alert__danger vkbm-confirm__auth-error"
											role="alert"
										>
											{ authError }
										</p>
									) }
									{ authFormHtml && (
										<div
											ref={ authFormContainerRef }
											className="vkbm-confirm__auth-form"
											dangerouslySetInnerHTML={ {
												__html: authFormHtml,
											} }
										/>
									) }
								</div>
							) }
						</div>
					) }

					{ /* ゲスト予約では、ログイン・新規登録へ切り替える案内を入力欄の箱の外（上）に置き、箱に寄せる。 */ }
					{ showGuestForm && ! guestSent ? (
						<div className="vkbm-confirm__guest">
							{ /* 「どちらでも」のときだけ、会員のお客様がログイン・新規登録へ切り替える案内を出す。 */ }
							{ bookingCustomerMode ===
								BOOKING_CUSTOMER_MODE.BOTH && (
								<GuestLoginPrompt
									showRegister={ guestCanRegister }
									onLogin={ () => {
										setAuthFocusPending( true );
										toggleAuthMode( 'login' );
									} }
									onRegister={ () => {
										setAuthFocusPending( true );
										toggleAuthMode( 'register' );
									} }
								/>
							) }
							{ renderInputsBox() }
						</div>
					) : (
						renderInputsBox()
					) }

					{ renderAgreements() }

					<div className="vkbm-confirm__actions">
						{ ! success && ! guestSent && showMinCapacityNote && (
							<p
								id="vkbm-confirm-min-capacity-note"
								className="vkbm-confirm__min-capacity-note description"
							>
								{ __(
									'If the minimum number of participants is not reached, the session may not take place.',
									'vk-booking-manager'
								) }
							</p>
						) }
						{ /* 会員登録せずに予約するときだけ、送信ボタンの直上で、予約が確定する流れを伝える。 */ }
						{ ! success && ! guestSent && showGuestForm && (
							<p className="vkbm-confirm__guest-submit-note">
								{ guestEmailVerificationRequired
									? __(
											'We will send you a confirmation email after you submit. Your reservation request will be complete when you open the link in the email.',
											'vk-booking-manager'
									  )
									: __(
											'Your tentative reservation will be received when you submit. We will email you once it is confirmed. Please check your email address before submitting.',
											'vk-booking-manager'
									  ) }
							</p>
						) }
						{ ! success &&
							draft?.ticket_required &&
							isLoggedIn &&
							! canManageReservations && (
								<TicketStatus
									state={ ticketState }
									menuUrl={ ticketMenuUrl() }
									phone={ providerPhone }
									isLoggedIn={ isLoggedIn }
									loginUrl={ `?draft=${ encodeURIComponent(
										draftToken
									) }&vkbm_auth=login` }
								/>
							) }
						{ ! success && ! guestSent && (
							<button
								type="button"
								className="vkbm-confirm__button vkbm-button vkbm-button__md vkbm-button__primary"
								onClick={ handleConfirm }
								disabled={ ! canSubmit }
								aria-describedby={
									showMinCapacityNote
										? 'vkbm-confirm-min-capacity-note'
										: undefined
								}
							>
								{ submitting
									? __( 'Processing…', 'vk-booking-manager' )
									: showGuestForm &&
									  guestEmailVerificationRequired
									? __(
											'Send confirmation email',
											'vk-booking-manager'
									  )
									: __(
											'Reserve with this content',
											'vk-booking-manager'
									  ) }
							</button>
						) }
						{ ! success &&
							! guestSent &&
							! submitting &&
							reselectUrl && (
								<a
									href={ reselectUrl }
									className="vkbm-button vkbm-button__sm vkbm-button__link vkbm-confirm__reselect"
									onClick={ handleReselectDatetime }
								>
									{ __(
										'Reselect date and time',
										'vk-booking-manager'
									) }
								</a>
							) }
						{ guestSent && (
							<GuestVerificationSent
								email={ guestSent.email }
								expiresAt={ guestSent.expiresAt }
								containerRef={ guestSentRef }
								onResend={ handleGuestResend }
							/>
						) }
						{ showSuccessMessage && (
							<BookingCompleteNotice
								title={ completeTitle }
								message={ completeMessage }
								statusMessage={
									isPendingComplete
										? __(
												'This is currently a tentative reservation. It is not confirmed yet.',
												'vk-booking-manager'
										  )
										: ''
								}
								containerRef={ completeNoticeRef }
								className={
									showGuestForm &&
									! guestEmailVerificationRequired
										? 'vkbm-confirm__complete--with-guest-help'
										: ''
								}
							>
								{ showGuestForm &&
									! guestEmailVerificationRequired && (
										<div className="vkbm-confirm__guest-complete-help vkbm-confirm__guest-sent-help">
											<p className="vkbm-confirm__complete-message">
												{ sprintf(
													__(
														/* translators: %s: email address to which reservation details were sent. */
														'We sent your reservation details to %s.',
														'vk-booking-manager'
													),
													guestContact.email.trim()
												) }
											</p>
											<h4 className="vkbm-confirm__guest-sent-subtitle">
												{ __(
													'If the email does not arrive',
													'vk-booking-manager'
												) }
											</h4>
											<p className="vkbm-confirm__complete-message">
												{ __(
													'Please check your spam folder.',
													'vk-booking-manager'
												) }
											</p>
											<p className="vkbm-confirm__complete-message">
												{ hasProviderPhoneNumber(
													providerPhone
												)
													? __(
															'If you entered the wrong email address, please call us.',
															'vk-booking-manager'
													  )
													: __(
															'If you entered the wrong email address, please contact us directly.',
															'vk-booking-manager'
													  ) }
											</p>
											{ hasProviderPhoneNumber(
												providerPhone
											) && (
												<p className="vkbm-confirm__complete-message">
													{ sprintf(
														__(
															'TEL %s',
															'vk-booking-manager'
														),
														providerPhone
													) }
												</p>
											) }
										</div>
									) }
							</BookingCompleteNotice>
						) }
						{ /* 予約確定時にチェックされていれば、お気に入り登録の結果を表示する。 */ }
						{ showSuccessMessage && favoriteSaved && (
							<p
								className="vkbm-alert vkbm-alert__success text-center"
								role="status"
							>
								{ __(
									'Added to favorites.',
									'vk-booking-manager'
								) }
							</p>
						) }
						{ showSuccessMessage && favoriteError && (
							<p
								className="vkbm-alert vkbm-alert__danger text-center"
								role="alert"
							>
								{ favoriteError }
							</p>
						) }
						{ ticketSubmitFailure && (
							<p
								className="vkbm-alert vkbm-alert__danger"
								role="alert"
							>
								{ __(
									'Your reservation could not be completed.',
									'vk-booking-manager'
								) }
								{ ticketState.error?.code !==
									ticketSubmitFailure.code &&
								ticketState.error?.message !==
									ticketSubmitFailure.message
									? ' ' + ticketSubmitFailure.message
									: '' }
							</p>
						) }
						{ submitError && (
							<p
								className="vkbm-alert vkbm-alert__danger"
								role="alert"
							>
								{ submitError }
							</p>
						) }
						{ ! attendeeRosterActive &&
							attendeeSubmitFallback &&
							! attendeeNameError && (
								<p
									className="vkbm-alert vkbm-alert__danger"
									role="alert"
								>
									{ attendeeSubmitFallback }
								</p>
							) }
					</div>
				</>
			) }
			<ReservationFooter model={ buildFooterModel( footerSettings ) } />
		</div>
	);
};
