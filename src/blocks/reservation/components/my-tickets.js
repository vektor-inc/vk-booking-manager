import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { dateI18n, getSettings } from '@wordpress/date';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * マイページの残数を取得し、古い応答を破棄する。
 * @param {boolean}                   enabled   取得を許可するか。
 * @param {() => void}                onSettled 状態を反映する直前の処理。
 * @param {(manual: boolean) => void} onStart   手動・自動の取得開始を伝える処理。
 * @return {Object} 表示状態と再取得操作。
 */
export function useMyTickets( enabled, onSettled, onStart ) {
	const [ state, setState ] = useState( {
		items: [],
		loading: true,
		visible: false,
	} );
	const sequence = useRef( 0 );
	const retry = useCallback(
		( manual = false ) => {
			if ( ! enabled ) {
				return;
			}
			onStart( manual === true );
			const request = ++sequence.current;
			setState( ( previous ) => ( {
				...previous,
				loading: true,
			} ) );
			apiFetch( { path: '/vkbm/v1/my-tickets', cache: 'no-store' } )
				.then( ( items ) => {
					if ( sequence.current === request ) {
						onSettled();
						setState( {
							items,
							loading: false,
							error: false,
							visible: items.length > 0,
						} );
					}
				} )
				.catch( ( failure ) => {
					if ( sequence.current === request ) {
						onSettled();
						const denied =
							failure?.code === 'ticket_member_required';
						setState( {
							items: [],
							loading: false,
							error: ! denied,
							visible: ! denied,
						} );
					}
				} );
		},
		[ enabled, onSettled, onStart ]
	);

	useEffect( () => {
		// 画面を開く・別タブから戻る・キャンセル完了で同じ取得処理を通す。
		retry();
		const visible = () => {
			if ( document.visibilityState === 'visible' ) {
				retry();
			}
		};
		window.addEventListener( 'focus', retry );
		window.addEventListener( 'vkbm-ticket-refresh', retry );
		document.addEventListener( 'visibilitychange', visible );
		return () => {
			++sequence.current;
			window.removeEventListener( 'focus', retry );
			window.removeEventListener( 'vkbm-ticket-refresh', retry );
			document.removeEventListener( 'visibilitychange', visible );
		};
	}, [ retry ] );
	return { ...state, retry };
}

/**
 * サイト書式で暦日を表示する。
 * @param {string} day 暦日。
 * @return {string} 表示日。
 */
function formatDay( day ) {
	return dateI18n(
		getSettings()?.formats?.date || 'Y/m/d',
		day + 'T00:00:00Z',
		'UTC'
	);
}

/**
 * 月別または合計の残数の見出しを返す。
 * @param {Object} period 対象月と残数。
 * @param {number} index  今月・来月の順番。
 * @return {string} 見出し。
 */
function periodLabel( period, index ) {
	if ( ! period.month ) {
		return __( 'Remaining uses', 'vk-booking-manager' );
	}
	const month = dateI18n(
		__( 'F', 'vk-booking-manager' ),
		period.month + '-01T00:00:00Z',
		'UTC'
	);
	return index === 0
		? sprintf(
				/* translators: %s: 月。 */ __(
					'This month (%s)',
					'vk-booking-manager'
				),
				month
		  )
		: sprintf(
				/* translators: %s: 月。 */ __(
					'Next month (%s)',
					'vk-booking-manager'
				),
				month
		  );
}

/**
 * 回数制限と使い切りを文字で伝える。
 * @param {number|null} remaining 残数。
 * @return {string} 表示文言。
 */
function remainingLabel( remaining ) {
	if ( remaining === null ) {
		return __( 'Unlimited', 'vk-booking-manager' );
	}
	return remaining <= 0
		? __( '0 uses remaining (used up)', 'vk-booking-manager' )
		: sprintf(
				/* translators: %d: 残り回数。 */ __(
					'%d uses remaining',
					'vk-booking-manager'
				),
				remaining
		  );
}

/**
 * チケットの属性を1行表示する。
 * @param {Object}        props          行の情報。
 * @param {string}        props.label    項目名。
 * @param {Object|string} props.children 値。
 * @return {JSX.Element} 定義リストの行。
 */
function Detail( { label, children } ) {
	return (
		<div className="vkbm-my-tickets__detail">
			<dt>{ label }</dt>
			<dd>{ children }</dd>
		</div>
	);
}

/**
 * チケット1付与の名前・残数・日付を表示する。
 * @param {Object} props      付与の情報。
 * @param {Object} props.item 表示用の付与。
 * @return {JSX.Element} 付与1件。
 */
function TicketItem( { item } ) {
	const deadline = item.ends_on || item.expires_on;
	return (
		<li>
			<h4>{ item.name }</h4>
			<dl>
				{ item.state === 'scheduled' ? (
					<>
						<Detail
							label={ __(
								'Ticket status',
								'vk-booking-manager'
							) }
						>
							{ __( 'Not started', 'vk-booking-manager' ) }
						</Detail>
						<Detail
							label={ __( 'Start date', 'vk-booking-manager' ) }
						>
							<time dateTime={ item.starts_on }>
								{ formatDay( item.starts_on ) }
							</time>
						</Detail>
					</>
				) : (
					item.periods.map( ( period, index ) => (
						<Detail
							key={ period.month || 'total' }
							label={ periodLabel( period, index ) }
						>
							{ remainingLabel( period.remaining ) }
						</Detail>
					) )
				) }
				{ deadline && (
					<Detail
						label={
							item.ends_on
								? __( 'End date', 'vk-booking-manager' )
								: __( 'Expiry date', 'vk-booking-manager' )
						}
					>
						<time dateTime={ deadline }>
							{ formatDay( deadline ) }
						</time>
					</Detail>
				) }
				{ item.granted_on && (
					<Detail label={ __( 'Grant date', 'vk-booking-manager' ) }>
						<time dateTime={ item.granted_on }>
							{ formatDay( item.granted_on ) }
						</time>
					</Detail>
				) }
			</dl>
		</li>
	);
}

/**
 * 本人のチケットを1つの枠に表示する。
 * @param {Object}  props         表示設定。
 * @param {boolean} props.enabled 種類登録済みの会員か。
 * @return {JSX.Element|null} チケット欄。
 */
export function MyTickets( { enabled } ) {
	const heading = useRef( null );
	const button = useRef( null );
	const fallback = useRef( null );
	const manualRetry = useRef( false );
	const restoreFocus = useRef( false );
	const retrying = useRef( false );
	const onStart = useCallback( ( manual ) => {
		// 自動取得が割り込んでも、手動再試行後のフォーカス復帰を保持する。
		if ( manual ) {
			manualRetry.current = true;
		}
	}, [] );
	const onSettled = useCallback( () => {
		// 手動再試行のボタンに留まっている場合だけ、消える後の行き先を記録する。
		restoreFocus.current =
			manualRetry.current && document.activeElement === button.current;
	}, [] );
	const { items, loading, error, retry, visible } = useMyTickets(
		enabled,
		onSettled,
		onStart
	);
	useEffect( () => {
		if ( loading ) {
			return;
		}
		retrying.current = false;
		if ( restoreFocus.current && ( ! error || ! visible ) ) {
			( heading.current || fallback.current )?.focus();
		}
		restoreFocus.current = false;
		manualRetry.current = false;
	}, [ loading, error, visible ] );
	if ( ! enabled ) {
		return null;
	}
	const message = loading
		? visible
			? __( 'Loading ticket information…', 'vk-booking-manager' )
			: ''
		: error
		? __( 'Could not load ticket information.', 'vk-booking-manager' )
		: '';
	return (
		<>
			<div className="visually-hidden" aria-live="off">
				<div role="status">{ message }</div>
			</div>
			{ visible && (
				<section
					className="vkbm-my-tickets"
					aria-label={ __( 'My tickets', 'vk-booking-manager' ) }
					aria-live="off"
				>
					<h3
						ref={ heading }
						tabIndex={ -1 }
						className="vkbm-confirm__group-title"
					>
						{ __( 'My tickets', 'vk-booking-manager' ) }
					</h3>
					{ ( loading || error ) && (
						<div
							className={
								loading
									? 'vkbm-alert vkbm-alert__info'
									: 'vkbm-alert vkbm-alert__danger'
							}
						>
							<p>{ message }</p>
							{ error && (
								<button
									ref={ button }
									type="button"
									className="vkbm-button vkbm-button__sm vkbm-button__secondary"
									aria-disabled={ loading }
									onClick={ () => {
										if ( loading || retrying.current ) {
											return;
										}
										retrying.current = true;
										fallback.current =
											button.current.closest(
												'[tabindex="-1"]'
											);
										retry( true );
									} }
								>
									{ __(
										'Reload ticket information',
										'vk-booking-manager'
									) }
								</button>
							) }
						</div>
					) }
					{ ! loading && ! error && (
						<div className="vkbm-confirm__summary">
							<ul className="vkbm-my-tickets__list">
								{ items.map( ( item ) => (
									<TicketItem key={ item.id } item={ item } />
								) ) }
							</ul>
						</div>
					) }
				</section>
			) }
		</>
	);
}
