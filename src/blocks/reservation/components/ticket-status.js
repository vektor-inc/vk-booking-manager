import { useEffect, useState } from '@wordpress/element';
import { dateI18n, getSettings } from '@wordpress/date';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * 会員の情報を公開キャッシュから分離し、古い応答を破棄する。
 * @param {boolean} required 対象メニューか。
 * @param {number}  menuId   メニューID。
 * @param {string}  date     予約日。
 * @param {number}  memberId 代理の会員ID。
 * @param {boolean} enabled  取得を許可するか。
 * @return {Object} 状況と再取得操作。
 */
export function useTicketStatus(
	required,
	menuId,
	date,
	memberId,
	enabled = true
) {
	const [ state, setState ] = useState( { loading: true } );
	const [ refresh, setRefresh ] = useState( 0 );
	const key = `${ menuId }:${ date }:${ memberId || '' }`;
	useEffect( () => {
		const focus = () => setRefresh( ( value ) => value + 1 );
		window.addEventListener( 'focus', focus );
		window.addEventListener( 'vkbm-ticket-refresh', focus );
		return () => {
			window.removeEventListener( 'focus', focus );
			window.removeEventListener( 'vkbm-ticket-refresh', focus );
		};
	}, [] );
	useEffect( () => {
		let active = true;
		if ( ! required || ! enabled ) {
			return;
		}
		setState( { loading: true, key } );
		const params = new URLSearchParams( { menu_id: menuId } );
		if ( date ) {
			params.set( 'date', date );
		}
		if ( memberId ) {
			params.set( 'member_id', memberId );
		}
		apiFetch( { path: `/vkbm/v1/ticket-status?${ params }` } )
			.then( ( result ) => {
				if ( active ) {
					setState( { ...result, key, loading: false } );
				}
			} )
			.catch( ( error ) => {
				if ( active ) {
					setState( { error, key, loading: false } );
				}
			} );
		return () => {
			active = false;
		};
	}, [ required, enabled, menuId, date, memberId, refresh, key ] );
	return {
		...state,
		loading: state.key !== key || state.loading,
		retry: () => {
			setState( { loading: true, key } );
			setRefresh( ( value ) => value + 1 );
		},
	};
}

/**
 * エラーの補助情報から、選び直せる日付を伝える。
 * @param {Object}  error    RESTエラー。
 * @param {boolean} selected 日時の選択状態。
 * @return {string} 次の行動。
 */
export function ticketGuidance( error, selected = true ) {
	const data = error?.data || {};
	const lines = [
		( ! selected && error?.code === 'ticket_empty' && data.month
			? sprintf(
					__( '%s: 0 uses remaining.', 'vk-booking-manager' ),
					dateI18n(
						__( 'F Y', 'vk-booking-manager' ),
						data.month + '-01T00:00:00Z',
						'UTC'
					)
			  )
			: error?.message ) ||
			__( 'Could not load ticket information.', 'vk-booking-manager' ),
	];
	if ( error?.code === 'ticket_expired' && data.ends_on ) {
		lines.push(
			sprintf(
				__( 'Choose a date on or before %s.', 'vk-booking-manager' ),
				dateI18n(
					getSettings()?.formats?.date || 'Y/m/d',
					data.ends_on + 'T00:00:00Z',
					'UTC'
				)
			)
		);
	}
	if ( error?.code === 'ticket_not_started' && data.starts_on ) {
		lines.push(
			sprintf(
				__( 'Choose a date on or after %s.', 'vk-booking-manager' ),
				dateI18n(
					getSettings()?.formats?.date || 'Y/m/d',
					data.starts_on + 'T00:00:00Z',
					'UTC'
				)
			)
		);
	}
	for ( const month of ( data.available_months || [] ).slice( 0, 2 ) ) {
		lines.push(
			sprintf(
				__( '%1$s: %2$s uses available.', 'vk-booking-manager' ),
				dateI18n(
					__( 'F Y', 'vk-booking-manager' ),
					month.month + '-01T00:00:00Z',
					'UTC'
				),
				month.remaining === null
					? __( 'Unlimited', 'vk-booking-manager' )
					: month.remaining
			)
		);
	}
	if ( error?.code === 'ticket_empty' && data.available_months?.length ) {
		lines.push(
			__( 'Choose a date in another month.', 'vk-booking-manager' )
		);
	}
	if (
		[ 'ticket_empty', 'ticket_no_ticket' ].includes( error?.code ) &&
		! data.available_months?.length
	) {
		lines.push(
			__(
				'Please contact us about obtaining a ticket, or choose another menu.',
				'vk-booking-manager'
			)
		);
	}
	return data.ticket
		? sprintf(
				__( '%1$s: %2$s', 'vk-booking-manager' ),
				data.ticket,
				lines.join( ' ' )
		  )
		: lines.join( ' ' );
}

/**
 * 今回使うチケットと、予約後の残り回数を表示する。
 * @param {Object}  props                 表示内容。
 * @param {string}  props.ticket          チケット名。
 * @param {?number} props.remaining_after 予約後の残数。
 * @return {?JSX.Element} 使用明細。
 */
export function TicketSummary( { ticket, remaining_after: remaining } ) {
	if ( ! ticket ) {
		return null;
	}
	return (
		<div className="vkbm-ticket-summary">
			<dl className="vkbm-confirm__summary-item">
				<dt className="vkbm-confirm__summary-item-title">
					{ __( 'Ticket to use', 'vk-booking-manager' ) }
				</dt>
				<dd className="vkbm-confirm__summary-item-value">{ ticket }</dd>
			</dl>
			<dl className="vkbm-confirm__summary-item">
				<dt className="vkbm-confirm__summary-item-title">
					{ __(
						'Uses remaining after reservation',
						'vk-booking-manager'
					) }
				</dt>
				<dd className="vkbm-confirm__summary-item-value">
					{ remaining === null
						? __( 'Unlimited', 'vk-booking-manager' )
						: remaining }
				</dd>
			</dl>
		</div>
	);
}

/**
 * 語順を各言語に任せ、ログイン案内を文ごとに折り返す。
 * @return {JSX.Element} チケット所持者への案内。
 */
export function TicketLoginPrompt() {
	return (
		<>
			<span className="vkbm-ticket-login-sentence">
				{ __( 'Already have a ticket?', 'vk-booking-manager' ) }
			</span>{ ' ' }
			<span className="vkbm-ticket-login-sentence">
				{ __( 'Please log in to book.', 'vk-booking-manager' ) }
			</span>
		</>
	);
}

/**
 * 読み込み・失敗・予約可否を同じ場所で知らせる。
 * @param {Object}                props             表示条件。
 * @param {Object}                props.state       残数取得結果。
 * @param {boolean}               props.isLoggedIn  ログイン状態。
 * @param {string}                props.loginUrl    ログイン先。
 * @param {boolean}               props.selected    日時の選択済み状態。
 * @param {function(Object):void} props.onLogin     ログイン前の引き継ぎ。
 * @param {string}                props.menuUrl     別メニューの選択先。
 * @param {string}                props.phone       店舗の電話番号。
 * @param {string}                props.registerUrl 新規登録先。
 * @return {JSX.Element} 案内。
 */
export function TicketStatus( {
	state,
	isLoggedIn = true,
	loginUrl,
	selected = true,
	onLogin,
	phone,
	menuUrl,
	registerUrl,
} ) {
	return (
		<section
			className={ `vkbm-ticket-status vkbm-alert vkbm-alert__${
				state.error || ! isLoggedIn ? 'warning' : 'info'
			}` }
			aria-live="polite"
		>
			<strong>
				{ __(
					'This menu requires a ticket to book.',
					'vk-booking-manager'
				) }
			</strong>
			{ ! isLoggedIn ? (
				<>
					<p>
						<TicketLoginPrompt />
					</p>
					<a
						className="vkbm-button vkbm-button__md vkbm-button__primary"
						href={ loginUrl }
						onClick={ onLogin }
					>
						{ __( 'Log in', 'vk-booking-manager' ) }
					</a>
					<p>
						{ __(
							'New customers should contact us about obtaining a ticket.',
							'vk-booking-manager'
						) }
					</p>
				</>
			) : state.loading ? (
				<p role="status">
					{ __(
						'Loading ticket information…',
						'vk-booking-manager'
					) }
				</p>
			) : state.error ? (
				<>
					<p role="alert">
						{ ticketGuidance( state.error, selected ) }
					</p>
					<button
						type="button"
						className="vkbm-button vkbm-button__link"
						onClick={ state.retry }
					>
						{ __(
							'Reload ticket information',
							'vk-booking-manager'
						) }
					</button>
				</>
			) : selected ? (
				<TicketSummary
					ticket={ state.ticket }
					remaining_after={ state.remaining_after }
				/>
			) : (
				<p>
					<span>
						{ state.ticket }
						{ state.month
							? ` (${ dateI18n(
									__( 'F Y', 'vk-booking-manager' ),
									state.month + '-01T00:00:00Z',
									'UTC'
							  ) })`
							: '' }
					</span>
					<br />
					{ state.remaining_after === null
						? __( 'Unlimited', 'vk-booking-manager' )
						: sprintf(
								__( '%d uses remaining', 'vk-booking-manager' ),
								state.remaining_after + 1
						  ) }
				</p>
			) }
			{ registerUrl && ! isLoggedIn && (
				<p>
					<a href={ registerUrl }>
						{ __( 'Register', 'vk-booking-manager' ) }
					</a>
				</p>
			) }
			{ menuUrl &&
				[ 'ticket_no_ticket', 'ticket_empty' ].includes(
					state.error?.code
				) && (
					<p>
						<a href={ menuUrl }>
							{ __(
								'Choose another menu',
								'vk-booking-manager'
							) }
						</a>
					</p>
				) }
			{ phone &&
				[ 'ticket_no_ticket', 'ticket_empty' ].includes(
					state.error?.code
				) &&
				! state.error?.data?.available_months?.length && (
					<p>
						<a href={ `tel:${ phone.replace( /[^+0-9]/g, '' ) }` }>
							{ sprintf(
								__( 'Phone: %s', 'vk-booking-manager' ),
								phone
							) }
						</a>
					</p>
				) }
		</section>
	);
}
