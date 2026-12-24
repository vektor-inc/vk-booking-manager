/** チケット付与日の暦日計算と送信前の表示。 */
( function () {
	/**
	 * WordPress 固有の接尾辞を除き、Intl が受け付ける言語を返す。
	 * @param {string} locale 画面の言語。
	 * @return {string} 日付表示の言語。
	 */
	function dateLocale( locale = 'en' ) {
		const parts = locale.replace( /_/g, '-' ).split( '-' );
		while ( parts.length ) {
			try {
				new Intl.DateTimeFormat( parts.join( '-' ) );
				return parts.join( '-' );
			} catch ( error ) {
				if ( ! ( error instanceof RangeError ) ) {
					throw error;
				}
				// Intl の言語タグに使えない接尾辞だけを順に除く。
				parts.pop();
			}
		}
		return 'en';
	}

	/**
	 * 有効期限をサイトから渡された暦日で計算する。
	 * @param {string} start 付与日。
	 * @param {number} value 期間。
	 * @param {string} unit  単位。
	 * @return {string} 有効期限。
	 */
	function expiry( start, value, unit ) {
		if ( ! validDate( start ) ) {
			return '';
		}
		const [ year, month, day ] = start.split( '-' ).map( Number );
		const date = new Date( 0 );
		date.setUTCFullYear( year, month - 1, day );
		if ( 'months' === unit ) {
			date.setUTCDate( 1 );
			date.setUTCMonth( date.getUTCMonth() + Number( value ) );
			const last = new Date(
				Date.UTC( date.getUTCFullYear(), date.getUTCMonth() + 1, 0 )
			).getUTCDate();
			date.setUTCDate( Math.min( day, last ) );
		} else {
			date.setUTCDate( day + Number( value ) );
		}
		return date.toISOString().slice( 0, 10 );
	}

	/**
	 * サーバーと同じく、暦日を繰り上げず厳密に照合する。
	 * @param {string} value 入力日。
	 * @return {boolean} 実在する暦日か。
	 */
	function validDate( value ) {
		if ( ! /^\d{4}-\d{2}-\d{2}$/.test( value ) || value.length !== 10 ) {
			return false;
		}
		const [ year, month, day ] = value.split( '-' ).map( Number );
		const date = new Date( 0 );
		date.setUTCFullYear( year, month - 1, day );
		return date.toISOString().slice( 0, 10 ) === value;
	}

	/** フォーム内の結果表示だけを更新する。 */
	function init() {
		const displayUpdates = new Map();
		const root = document.querySelector( '.vkbm-member-tickets' );
		// 選択中の種類と表示中の種類が違う間は、前の種類を付与させない。
		root?.querySelectorAll( '[data-ticket-type-picker]' ).forEach(
			( picker ) => {
				const select = picker.querySelector( 'select' );
				const grant = picker.parentElement.querySelector(
					'form[method="post"]'
				);
				if ( ! grant ) {
					return;
				}
				const grantedType =
					grant.querySelector( '[name="type_id"]' ).value;
				displayUpdates.set( picker, () => {
					const changed = select.value !== grantedType;
					grant.hidden = changed;
					grant
						.querySelectorAll( 'input, button, select' )
						.forEach( ( field ) => {
							field.disabled = changed;
						} );
				} );
			}
		);
		// ボタン文言はイベントの発生元ではなく、いま選ばれている終わり方に合わせる。
		root?.querySelectorAll( 'form' ).forEach( ( form ) => {
			if (
				! form.querySelector(
					'[data-submit-label], [data-ticket-cancellations]'
				)
			) {
				return;
			}
			displayUpdates.set( form, () => {
				const selected = form.querySelector(
					'[data-submit-label]:checked'
				);
				const action =
					selected?.value ||
					form.querySelector( '[name="ticket_action"]' )?.value;
				form.querySelectorAll( '[data-ticket-cancellations]' ).forEach(
					( group ) => {
						group.hidden =
							group.dataset.ticketCancellations !== action;
						group.querySelector( 'input' ).disabled = group.hidden;
					}
				);
				if ( selected ) {
					form.querySelector( '[type="submit"]' ).value =
						selected.dataset.submitLabel;
				}
			} );
		} );
		// 対応ブラウザでは、変更フォームを会員情報付きのダイアログにする。
		root?.querySelectorAll( 'details' ).forEach( ( details ) => {
			const summary = details.querySelector( 'summary' );
			const dialog = document.createElement( 'dialog' );
			if ( typeof dialog.showModal !== 'function' ) {
				return;
			}
			dialog.className = 'vkbm-member-tickets vkbm-ticket-dialog';
			const heading = document.createElement( 'h2' );
			heading.textContent =
				details.dataset.dialogTitle || summary.textContent;
			// 翻訳済みの文中でチケット名だけを折り返しの単位にする。
			const ticketName = details.dataset.ticketName;
			const title = heading.textContent;
			const nameIndex = ticketName ? title.indexOf( ticketName ) : -1;
			if ( nameIndex >= 0 ) {
				const name = document.createElement( 'span' );
				name.className = 'vkbm-ticket-dialog-name';
				name.textContent = ticketName;
				heading.replaceChildren(
					title.slice( 0, nameIndex ),
					name,
					title.slice( nameIndex + ticketName.length )
				);
			}
			const context = document.createElement( 'p' );
			context.textContent = [
				root.querySelector( ':scope > h2' )?.textContent,
				details.closest( 'tr' )?.cells[ 0 ]?.firstChild?.textContent,
			]
				.filter( Boolean )
				.join( ' / ' );
			dialog.setAttribute(
				'aria-label',
				heading.textContent + ' / ' + context.textContent
			);
			dialog.append( heading );
			if ( ! details.dataset.dialogTitle ) {
				dialog.append( context );
			}
			Array.from( details.children )
				.filter( ( child ) => child !== summary )
				.forEach( ( child ) => dialog.append( child ) );
			const back = document.createElement( 'button' );
			back.type = 'button';
			back.className = 'button';
			back.textContent = root.dataset.back;
			back.addEventListener( 'click', () => dialog.close() );
			dialog.append( back );
			document.body.append( dialog );
			summary.classList.add( 'button' );
			const review = new URLSearchParams( window.location.search );
			const reviewing =
				details.dataset.grantId === review.get( 'review_grant' );
			if (
				reviewing &&
				[ 'end', 'cancel' ].includes( review.get( 'review_action' ) )
			) {
				dialog
					.querySelectorAll( '[name="ticket_action"][type="radio"]' )
					.forEach( ( field ) => {
						field.checked =
							field.value === review.get( 'review_action' );
					} );
			}
			const open = () => {
				dialog.querySelectorAll( 'form' ).forEach( ( form ) => {
					displayUpdates.get( form )?.();
				} );
				dialog.showModal();
			};
			summary.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				open();
			} );
			if ( reviewing ) {
				const error = root.querySelector( '.notice-error' );
				if ( error ) {
					error.setAttribute( 'role', 'alert' );
					error.classList.add( 'inline' );
					dialog.prepend( error );
				}
				open();
			}
		} );
		document
			.querySelectorAll( '[data-ticket-preview]' )
			.forEach( ( output ) => {
				const form = output.closest( 'form' );
				const rules = JSON.parse( output.dataset.ticketPreview );
				displayUpdates.set( form, () => {
					// 空欄を既定回数で補うと、保存できない結果が表示される。
					output.textContent = '';
					const usesField = form.elements.uses;
					if (
						usesField &&
						! /^[1-9][0-9]{0,3}(?![\s\S])/.test( usesField.value )
					) {
						return;
					}
					const uses = usesField ? usesField.value : rules.uses;
					if ( rules.add_balances ) {
						const month = form.elements.target_month?.value || '';
						const monthField = form.elements.target_month;
						if (
							monthField &&
							( ! month ||
								! Array.from( monthField.options ).some(
									( option ) => option.value === month
								) )
						) {
							return;
						}
						const before = rules.add_balances[ month ];
						if ( ! Number.isFinite( before ) ) {
							return;
						}
						output.textContent =
							rules.remaining.replace( '%d', before ) +
							' → ' +
							rules.remaining.replace(
								'%d',
								before + Number( uses )
							);
						return;
					}
					const start = form.elements.starts_on?.value || '';
					// 月は選択範囲、日は実在日と有効期限を照合する。
					if ( rules.grant_mode === 'monthly' ) {
						const lastMonth = rules.today
							? expiry(
									rules.today.slice( 0, 7 ) + '-01',
									12,
									'months'
							  ).slice( 0, 7 )
							: '';
						if (
							start.length !== 7 ||
							! validDate( start + '-01' ) ||
							( rules.today &&
								( start < rules.today.slice( 0, 7 ) ||
									start > lastMonth ) )
						) {
							return;
						}
					} else if ( ! validDate( start ) ) {
						return;
					}
					const remaining =
						rules.uses === null
							? rules.unlimited
							: rules.remaining.replace( '%d', uses );
					const end =
						rules.grant_mode === 'once'
							? expiry(
									start,
									rules.validity_value,
									rules.validity_unit
							  )
							: rules.contracted;
					if (
						rules.grant_mode === 'once' &&
						rules.today &&
						end < rules.today
					) {
						return;
					}
					const date = new Date(
						start.length === 7
							? start + '-01T00:00:00Z'
							: start + 'T00:00:00Z'
					);
					const formatDate = ( value, monthOnly = false ) =>
						new Intl.DateTimeFormat( dateLocale( rules.locale ), {
							year: 'numeric',
							month: 'long',
							...( monthOnly ? {} : { day: 'numeric' } ),
							timeZone: 'UTC',
						} ).format( value );
					if (
						rules.grant_mode === 'monthly' &&
						rules.uses === null &&
						rules.monthly_unlimited_format
					) {
						output.textContent =
							rules.name +
							': ' +
							rules.monthly_unlimited_format.replace(
								'%s',
								formatDate( date, true )
							) +
							' ' +
							rules.continues;
						return;
					}
					if (
						rules.grant_mode === 'monthly' &&
						rules.monthly_format
					) {
						output.textContent =
							rules.name +
							': ' +
							rules.monthly_format
								.replace(
									'%1$s',
									rules.uses === null
										? rules.unlimited
										: rules.uses_format.replace(
												'%d',
												uses
										  )
								)
								.replace( '%2$s', formatDate( date, true ) ) +
							' ' +
							rules.continues;
						return;
					}
					output.textContent =
						( rules.name ? rules.name + ': ' : '' ) +
						rules.format
							.replace( '%1$s', remaining )
							.replace(
								'%2$s',
								rules.locale && end
									? formatDate(
											new Date( end + 'T00:00:00Z' )
									  )
									: end
							);
				} );
			} );
		// ブラウザの復元は入力イベントを発火しないため、初期化後の復元も同期する。
		displayUpdates.forEach( ( sync, form ) => {
			form.addEventListener( 'input', sync );
			form.addEventListener( 'change', sync );
			window.addEventListener( 'pageshow', sync );
			sync();
		} );
	}
	if ( typeof module !== 'undefined' ) {
		module.exports = { expiry, init };
	}
	if ( typeof document !== 'undefined' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	}
} )();
