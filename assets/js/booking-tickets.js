/* global vkbmBookingTickets */
( () => {
	/** 入力保持、変更制限、保存前のチケット確認を設定する。 */
	function init() {
		const config = vkbmBookingTickets;
		const form = document.getElementById( 'post' );
		if ( ! form ) {
			return;
		}
		// 保存を断ったときだけ、同じ利用者・予約の入力を戻す。
		/**
		 * 階層を持つ追加項目も同じ名前で戻す。
		 *
		 * @param {string}                            name  入力名。
		 * @param {string|number|boolean|Object|null} value 保存前の値。
		 */
		function restore( name, value ) {
			if ( value && typeof value === 'object' ) {
				Object.entries( value ).forEach( ( [ key, item ] ) =>
					restore( `${ name }[${ key }]`, item )
				);
				return;
			}
			let field = form.elements[ name ];
			if ( ! field ) {
				field = document.createElement( 'input' );
				field.type = 'hidden';
				field.name = name;
				form.append( field );
			}
			if ( field.type === 'checkbox' ) {
				field.checked = Boolean( value ) && value !== '0';
			} else {
				field.value = value ?? '';
			}
		}
		if ( config.input ) {
			// 旧画面の欠落値も保持し、再表示で最新状態に置き換えない。
			if (
				config.locked &&
				! Object.hasOwn( config.input, 'expected_status' )
			) {
				restore( 'vkbm_booking[expected_status]', '' );
			}
			form.querySelectorAll(
				'input[type="checkbox"][name^="vkbm_booking["]'
			).forEach( ( field ) => {
				field.checked = false;
			} );
		}
		Object.entries( config.input || {} ).forEach( ( [ name, value ] ) =>
			restore( `vkbm_booking[${ name }]`, value )
		);
		if ( config.restoreMember ) {
			const name = form.querySelector( '[data-vkbm-reserver-name]' );
			const email = form.querySelector( '[data-vkbm-reserver-email]' );
			if ( name ) {
				name.textContent = config.restoreMember.label;
			}
			if ( email ) {
				email.textContent = config.restoreMember.email;
				email.hidden = ! config.restoreMember.email;
			}
		}
		// 全値を戻してから、依存する表示・選択肢をまとめて再計算する。
		if ( config.input ) {
			form.dispatchEvent(
				new Event( 'vkbm:booking-restored', { bubbles: true } )
			);
		}
		const date = form.elements[ 'vkbm_booking[date]' ];
		if ( config.locked && date ) {
			const settings = config.dateSettings || { readonly: true };
			date.readOnly = settings.readonly;
			date.min = settings.min || '';
			date.max = settings.max || '';
			const description = document.createElement( 'p' );
			description.className = 'description';
			description.id = 'vkbm-ticket-date-description';
			description.textContent = settings.description || '';
			const error = document.createElement( 'p' );
			error.id = 'vkbm-ticket-date-error';
			error.className = 'vkbm-alert vkbm-alert__danger';
			error.setAttribute( 'role', 'alert' );
			date.after( description, error );
			date.setAttribute(
				'aria-describedby',
				`${ description.id } ${ error.id }`
			);
			// ブラウザの文言に任せず、入力欄の下へ同じ理由を表示する。
			const validate = () => {
				const invalid =
					! date.readOnly &&
					( ! date.value ||
						( date.min && date.value < date.min ) ||
						( date.max && date.value > date.max ) );
				error.textContent = invalid ? settings.error : '';
				error.hidden = ! invalid;
				date.setCustomValidity( invalid ? settings.error : '' );
				date.setAttribute(
					'aria-invalid',
					String( Boolean( invalid ) )
				);
			};
			date.addEventListener( 'input', validate );
			date.addEventListener( 'change', validate );
			date.addEventListener( 'invalid', ( event ) => {
				event.preventDefault();
				validate();
				// 標準の検証順を保ち、最初の不正欄が日付のときだけ案内する。
				if (
					Array.from( form.elements ).find(
						( field ) =>
							field.willValidate && ! field.validity.valid
					) === date
				) {
					date.focus( { preventScroll: true } );
					const top = date.getBoundingClientRect().top;
					const bottom = error.getBoundingClientRect().bottom;
					window.scrollBy( {
						top: ( top + bottom - window.innerHeight ) / 2,
						behavior: window.matchMedia(
							'(prefers-reduced-motion: reduce)'
						).matches
							? 'instant'
							: 'smooth',
					} );
				}
			} );
			window.addEventListener( 'pageshow', validate );
			validate();
		}
		const status = form.elements[ 'vkbm_booking[status]' ];
		if ( status && config.statusMessages ) {
			const notice = document.createElement( 'p' );
			notice.className = 'description';
			notice.setAttribute( 'role', 'status' );
			notice.setAttribute( 'aria-live', 'polite' );
			status.after( notice );
			const refreshStatus = () => {
				notice.textContent =
					config.statusMessages[ status.value ] || '';
				notice.hidden = ! notice.textContent;
			};
			status.addEventListener( 'change', refreshStatus );
			window.addEventListener( 'pageshow', refreshStatus );
			refreshStatus();
		}

		if ( config.locked ) {
			[
				'guests',
				'service_id_select',
				'allow_service_change',
				'author_id',
			].forEach( ( name ) => {
				const field = form.elements[ `vkbm_booking[${ name }]` ];
				if ( field ) {
					if (
						field.tagName === 'INPUT' &&
						field.type !== 'checkbox'
					) {
						field.readOnly = true;
					} else {
						field.disabled = true;
					}
				}
			} );
			form.querySelectorAll(
				'.vkbm-reserver__actions, .vkbm-reserver__panel'
			).forEach( ( element ) => {
				element.hidden = true;
			} );
			return;
		}
		let version = 0;
		const output = document.querySelector(
			'[data-ticket-booking-preview]'
		);
		form.querySelector( '[data-vkbm-reserver-value]' )
			?.closest( '.vkbm-reserver' )
			?.after( output );
		const memberLink = form.querySelector( '[data-ticket-member-link]' );
		if ( output && memberLink ) {
			output.after( memberLink.parentElement );
		}

		/** 選択変更中の古い応答は使わない。 */
		async function refresh() {
			const current = ++version;
			const value = ( name ) =>
				form.elements[ `vkbm_booking[${ name }]` ]?.value;
			const memberLink = form.querySelector(
				'[data-ticket-member-link]'
			);
			if ( memberLink && config.memberUrl ) {
				const memberUrl = new URL( config.memberUrl );
				memberUrl.searchParams.set(
					'member',
					value( 'author_id' ) || '0'
				);
				memberLink.href = memberUrl.href;
			}
			const menu = form.elements[ 'vkbm_booking[allow_service_change]' ]
				?.checked
				? value( 'service_id_select' )
				: value( 'service_id' );
			if (
				! menu ||
				! value( 'date' ) ||
				( String( menu ) === String( config.initialMenu ) &&
					! config.initialRequired )
			) {
				output.hidden = true;
				if ( memberLink ) {
					memberLink.parentElement.hidden = true;
				}
				return;
			}
			const url = new URL( config.url );
			url.searchParams.set( 'menu_id', menu );
			url.searchParams.set( 'member_id', value( 'author_id' ) || '0' );
			url.searchParams.set( 'date', value( 'date' ) );
			output.hidden = false;
			output.textContent = config.loading;
			try {
				const response = await fetch( url, {
					headers: { 'X-WP-Nonce': config.nonce },
					cache: 'no-store',
				} );
				const result = await response.json();
				if ( current !== version ) {
					return;
				}
				output.hidden = result.required === false;
				if ( memberLink ) {
					memberLink.parentElement.hidden = result.required === false;
				}
				output.classList.toggle( 'vkbm-alert__warning', ! response.ok );
				output.classList.toggle( 'vkbm-alert__info', response.ok );
				output.textContent =
					result.message ||
					( result.ticket
						? `${ result.ticket }: ${
								result.remaining_after === null
									? config.unlimited
									: config.remaining.replace(
											'%d',
											result.remaining_after
									  )
						  }`
						: '' );
			} catch ( error ) {
				if ( current === version ) {
					output.hidden = false;
					output.textContent = config.failed;
				}
			}
		}
		form.addEventListener( 'change', refresh );
		window.addEventListener( 'focus', refresh );
		refresh();
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
