// ページ内の全ブロックを委譲イベントで扱い、動的に追加されたリンクも開けるようにする。
let activeDialog;
let opener;
let scrollStyles;
let pointerDownTarget;

// 本文の選択を背景クリックと区別する。
document.addEventListener( 'pointerdown', ( event ) => {
	pointerDownTarget = event.target;
} );

document.addEventListener( 'click', ( event ) => {
	const trigger = event.target.closest( '[data-vkbm-policy-open]' );
	if ( ! trigger ) {
		return;
	}
	const dialog = document.getElementById( trigger.dataset.vkbmPolicyOpen );
	if ( ! dialog || dialog.open || activeDialog ) {
		return;
	}
	opener = trigger;
	activeDialog = dialog;
	// shorthand にまとめて読むと片軸だけの指定が失われるため、両軸を個別に保存する。
	scrollStyles = [ document.documentElement, document.body ].map(
		( element ) => {
			const axes = [ 'overflow-x', 'overflow-y' ].map( ( property ) => ( {
				property,
				value: element.style.getPropertyValue( property ),
				priority: element.style.getPropertyPriority( property ),
			} ) );
			element.style.setProperty( 'overflow', 'hidden' );
			return { element, axes };
		}
	);
	dialog.addEventListener(
		'close',
		() => {
			for ( const { element, axes } of scrollStyles ) {
				element.style.removeProperty( 'overflow' );
				for ( const { property, value, priority } of axes ) {
					if ( value ) {
						element.style.setProperty( property, value, priority );
					} else {
						element.style.removeProperty( property );
					}
				}
			}
			activeDialog = null;
			opener?.focus();
		},
		{ once: true }
	);
	dialog.showModal();
	dialog.querySelector( '[data-vkbm-policy-close]' ).focus();
} );

// 背景と閉じるボタンで閉じる。Escはdialogの標準動作に任せる。
document.addEventListener( 'click', ( event ) => {
	if ( ! activeDialog ) {
		return;
	}
	if (
		( event.target === activeDialog &&
			pointerDownTarget === activeDialog ) ||
		event.target.closest( '[data-vkbm-policy-close]' )
	) {
		activeDialog.close();
	}
} );
