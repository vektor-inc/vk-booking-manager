import { __, sprintf } from '@wordpress/i18n';

export const normalizePriceValue = ( value ) => {
	if ( value === null || value === undefined ) {
		return null;
	}

	if ( typeof value === 'number' && Number.isFinite( value ) && value >= 0 ) {
		return value;
	}

	if ( typeof value === 'string' ) {
		const trimmed = value.trim();

		if ( trimmed === '' ) {
			return null;
		}

		const parsed = Number( trimmed );

		if ( Number.isFinite( parsed ) && parsed >= 0 ) {
			return parsed;
		}
	}

	return null;
};

const resolveDefaultCurrencySymbol = () => {
	if ( typeof window === 'undefined' ) {
		return '$';
	}

	// ページの言語は通貨記号に使わず、PHP がサイト設定から解決した値を受け取る。
	return window?.vkbmReservationConfig?.defaultCurrencySymbol || '$';
};

/**
 * 金額を通貨記号つきの文字列に整える。
 *
 * 既定では 0 を「Free」と表示する。返金額のように 0 円を通貨表記（例: ¥0）で出したいときは
 * `showZeroAmount` を true にする（他の呼び出し元の表示は変わらない）。
 *
 * @param {number|string|null} value          金額。
 * @param {string|null}        currencySymbol 通貨記号。
 * @param {boolean}            showZeroAmount 0 を「Free」にせず通貨表記で出すか。
 * @return {string} 整えた文字列。金額が不正なら空文字。
 */
export const formatCurrency = (
	value,
	currencySymbol = null,
	showZeroAmount = false
) => {
	const normalized = normalizePriceValue( value );

	if ( normalized === null ) {
		return '';
	}
	if ( normalized === 0 && ! showZeroAmount ) {
		return __( 'Free', 'vk-booking-manager' );
	}

	let formatter;
	try {
		formatter = new Intl.NumberFormat( resolveNumberFormatLocale() );
	} catch ( error ) {
		formatter = new Intl.NumberFormat( 'ja-JP' );
	}
	const formattedAmount = formatter.format( normalized );

	const trimmedSymbol =
		typeof currencySymbol === 'string' ? currencySymbol.trim() : '';
	const resolvedSymbol =
		trimmedSymbol !== '' ? trimmedSymbol : resolveDefaultCurrencySymbol();

	if ( resolvedSymbol !== '' ) {
		return `${ resolvedSymbol }${ formattedAmount }`;
	}

	return sprintf(
		/* translators: %s: price amount */
		__( '$%s', 'vk-booking-manager' ),
		formattedAmount
	);
};

const resolveNumberFormatLocale = () => {
	if ( typeof window === 'undefined' ) {
		return 'ja-JP';
	}

	const locale = window?.vkbmCurrentUserBootstrap?.locale;
	if ( typeof locale === 'string' && locale.trim() !== '' ) {
		return locale.trim();
	}

	return 'ja-JP';
};

export const extractMenuBasePrice = ( menu ) => {
	if ( ! menu ) {
		return null;
	}

	const candidates = [
		menu?.meta?.vkbm_base_price,
		menu?.meta?._vkbm_base_price,
		menu?._vkbm_base_price,
		menu?.price,
	];

	for ( const candidate of candidates ) {
		const normalized = normalizePriceValue( candidate );
		if ( normalized !== null ) {
			return normalized;
		}
	}

	return null;
};
