/** チケットの条件表示と欄別の入力確認。 */
( () => {
	// 空一覧の案内を標準見出し・通知の直下にまとめる。
	const empty = document.querySelector( '.vkbm-ticket-empty' );
	if ( empty ) {
		const list = document.getElementById( 'posts-filter' );
		list.before( empty );
		empty.hidden = false;
		list.hidden = true;
		document
			.querySelector( '.wrap .page-title-action' )
			?.setAttribute( 'hidden', '' );
	}
	const root = document
		.getElementById( 'vkbm-ticket-name' )
		?.closest( 'form' );
	if ( ! root ) {
		return;
	}
	const form = root.closest( 'form' );
	const mode = () =>
		root.querySelector( '[name="vkbm_ticket[grant_mode]"]:checked' ).value;
	const unlimited = () =>
		root.querySelector( '[name="vkbm_ticket[unlimited]"]:checked' ).value;
	const uses = root.querySelector( '[name="vkbm_ticket[uses]"]' );
	const validity = root.querySelector( '#vkbm-ticket-validity' );
	const menus = [ ...root.querySelectorAll( '[type="checkbox"]' ) ];
	const update = () => {
		const once = mode() === 'once';
		const infinite = unlimited() === '1';
		root.querySelectorAll( '[data-once]' ).forEach( ( el ) => {
			el.hidden = ! once;
		} );
		root.querySelectorAll( '[data-monthly]' ).forEach( ( el ) => {
			el.hidden = once;
		} );
		root.querySelector( '#vkbm-ticket-count' ).hidden = infinite;
		root.querySelector( '#vkbm-ticket-month-validity' ).hidden =
			once || infinite;
		root.querySelector( '#vkbm-ticket-contract-validity' ).hidden =
			once || ! infinite;
		root.querySelector( '#vkbm-ticket-selected' ).textContent =
			menus.filter( ( el ) => el.checked ).length;
	};
	root.addEventListener( 'change', update );
	// 日本語変換の確定を残し、通常のEnterによる意図しない保存を防ぐ。
	root.querySelector( '#vkbm-ticket-search' ).addEventListener(
		'keydown',
		( event ) => {
			if (
				event.key === 'Enter' &&
				! event.isComposing &&
				event.keyCode !== 229
			) {
				event.preventDefault();
			}
		}
	);
	root.querySelector( '#vkbm-ticket-search' ).addEventListener(
		'input',
		( event ) => {
			const query = event.target.value.toLocaleLowerCase();
			menus.forEach( ( el ) => {
				el.closest( 'label' ).hidden = ! el
					.closest( 'label' )
					.textContent.toLocaleLowerCase()
					.includes( query );
			} );
			root.querySelectorAll( '.vkbm-ticket-menu-group' ).forEach(
				( group ) => {
					group.hidden = ! [
						...group.querySelectorAll( 'label' ),
					].some( ( label ) => ! label.hidden );
				}
			);
		}
	);
	// 送信前・サーバー側とも、エラーの種類から入力欄を特定する。
	const inputs = {
		post_title: root.querySelector( '#vkbm-ticket-name' ),
		uses,
		validity_value: validity,
		menu_ids: root.querySelector( '#vkbm-ticket-search' ),
		grant_mode: root.querySelector( '[name="vkbm_ticket[grant_mode]"]' ),
		validity_unit: root.querySelector(
			'[name="vkbm_ticket[validity_unit]"]'
		),
	};
	const describeError = ( error, key, invalid ) => {
		const input = inputs[ key ];
		if ( ! input ) {
			return null;
		}
		error.id = `vkbm-ticket-error-${ key }`;
		input.setAttribute( 'aria-invalid', String( invalid ) );
		input.setAttribute( 'aria-describedby', error.id );
		return input;
	};
	// ブラウザ標準の検証より先に、最初のエラーへ案内する。
	form.noValidate = true;
	form.addEventListener( 'submit', ( event ) => {
		const name = root.querySelector( '#vkbm-ticket-name' );
		const integer = ( el ) =>
			/^[1-9][0-9]*$/.test( el.value ) && Number( el.value ) <= 9999;
		const checks = [
			[ 'post_title', name.value.trim().length > 0 ],
			[ 'uses', unlimited() === '1' || integer( uses ) ],
			[ 'validity_value', mode() !== 'once' || integer( validity ) ],
			[ 'menu_ids', menus.some( ( el ) => el.checked ) ],
		];
		let first;
		checks.forEach( ( [ key, valid ] ) => {
			const error = root.querySelector( `[data-error="${ key }"]` );
			error.hidden = valid;
			const input = describeError( error, key, ! valid );
			if ( ! valid && ! first ) {
				first = input;
			}
		} );
		if ( first ) {
			event.preventDefault();
			first.focus();
		}
	} );
	// サーバー側のエラーも該当欄の直下に移す。
	root.querySelectorAll( '[data-server-error]' ).forEach( ( error ) => {
		const target = root.querySelector(
			`[data-error="${ error.dataset.serverError }"]`
		);
		if ( target ) {
			target.textContent = error.textContent;
			target.hidden = false;
			error.remove();
		}
	} );
	update();
	let firstServerInput;
	root.querySelectorAll( '[data-error]:not([hidden])' ).forEach(
		( error ) => {
			const input = describeError( error, error.dataset.error, true );
			firstServerInput ||= input;
		}
	);
	firstServerInput?.focus();
} )();
