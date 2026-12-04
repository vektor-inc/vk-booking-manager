/** メール案内の追加・並べ替え・削除を扱う。 */
( () => {
	const root = document.getElementById( 'vkbm-email-guidance' );
	if ( ! root ) {
		return;
	}
	const list = root.querySelector( '.vkbm-email-guidance-list' );
	const add = root.querySelector( '.vkbm-email-guidance-add' );
	const empty = root.querySelector( '.vkbm-email-guidance-empty' );
	const status = root.querySelector( '.vkbm-email-guidance-status' );
	const rows = () => [
		...list.querySelectorAll( '.vkbm-email-guidance-item' ),
	];
	const refresh = () => {
		const items = rows();
		empty.hidden = items.length > 0;
		items.forEach( ( item, index ) => {
			const number = String( index + 1 );
			item.querySelector( '.vkbm-email-guidance-title' ).textContent =
				root.dataset.number.replace( '%s', number );
			const selected = [
				...item.querySelectorAll( 'input[data-target]:checked' ),
			].map( ( input ) => input.dataset.label );
			item.querySelector(
				'.vkbm-email-guidance-target-summary'
			).textContent = `${ root.dataset.emails } ${
				selected.length ? selected.join( '・' ) : root.dataset.none
			}`;
			item.querySelector( '.vkbm-email-guidance-warning' ).hidden =
				selected.length > 0;
			[ 'up', 'down', 'remove' ].forEach( ( action ) => {
				item.querySelector(
					`.vkbm-email-guidance-${ action }`
				).setAttribute(
					'aria-label',
					root.dataset[ action ].replace( '%s', number )
				);
			} );
			item.querySelector( '.vkbm-email-guidance-up' ).setAttribute(
				'aria-disabled',
				String( index === 0 )
			);
			item.querySelector( '.vkbm-email-guidance-down' ).setAttribute(
				'aria-disabled',
				String( index === items.length - 1 )
			);
			item.querySelectorAll( '[name]' ).forEach( ( field ) => {
				field.name = field.name.replace(
					/\[email_guidance_items\]\[[^\]]+\]/,
					`[email_guidance_items][${ index }]`
				);
			} );
			item.querySelector(
				'textarea'
			).id = `vkbm-email-guidance-text-${ index }`;
			item.querySelector(
				'label[for^="vkbm-email-guidance-text-"]'
			).htmlFor = `vkbm-email-guidance-text-${ index }`;
		} );
	};
	const generateId = () => {
		const chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		const bytes = new Uint8Array( 8 );
		crypto.getRandomValues( bytes );
		return `cf_${ [ ...bytes ]
			.map( ( byte ) => chars[ byte % chars.length ] )
			.join( '' ) }`;
	};
	add.addEventListener( 'click', () => {
		const fragment = root
			.querySelector( 'template' )
			.content.cloneNode( true );
		const item = fragment.querySelector( '.vkbm-email-guidance-item' );
		const id = generateId();
		item.dataset.id = id;
		item.querySelector( '.vkbm-email-guidance-id' ).value = id;
		list.append( fragment );
		refresh();
		item.querySelector( 'textarea' ).focus();
	} );
	list.addEventListener( 'change', refresh );
	list.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		if ( ! button ) {
			return;
		}
		const item = button.closest( '.vkbm-email-guidance-item' );
		const items = rows();
		const index = items.indexOf( item );
		if (
			button.classList.contains( 'vkbm-email-guidance-up' ) &&
			index > 0
		) {
			list.insertBefore( item, items[ index - 1 ] );
		} else if (
			button.classList.contains( 'vkbm-email-guidance-down' ) &&
			index < items.length - 1
		) {
			list.insertBefore( items[ index + 1 ], item );
		} else if (
			button.classList.contains( 'vkbm-email-guidance-remove' )
		) {
			if (
				item.dataset.translations === '1' &&
				! window.confirm( root.dataset.confirm )
			) {
				return;
			}
			item.remove();
			refresh();
			(
				rows()[ Math.min( index, rows().length - 1 ) ]?.querySelector(
					'textarea'
				) || add
			).focus();
			status.textContent = root.dataset.remove.replace(
				'%s',
				String( index + 1 )
			);
			return;
		} else {
			return;
		}
		refresh();
		button.focus();
		status.textContent = button.getAttribute( 'aria-label' );
	} );
	refresh();
} )();
