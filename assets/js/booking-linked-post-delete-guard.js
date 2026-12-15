/**
 * 予約が紐づく投稿の削除ガードで使う共通ダイアログ。
 *
 * - ゴミ箱へ移動（個別・一括）: 対応中の予約があれば警告ダイアログを出す。実行自体は止めない
 *   （「続行してゴミ箱へ移動」で本来のリンク・フォーム送信をそのまま行う）。
 * - 完全に削除（個別）: 紐づく予約があればブロックダイアログを出し、そのリンクへは遷移させない
 *   （「それでも削除する」ボタンは置かない。サーバー側 pre_delete_post でも二重に防ぐ）。
 * - 一括の「ゴミ箱を空にする」・一括の完全削除は事前ダイアログでは介入しない
 *   （サーバー側で対象ごとにスキップし、実行後の通知でまとめて知らせる仕様のため）。
 *
 * ダイアログの部品は共通部品 admin-guard-dialog.js（window.vkbmGuardDialog）を使う。
 *
 * @param {Object} config 対象画面の設定と表示文言。
 */
window.vkbmInitDeleteGuard = function ( config ) {
	'use strict';

	const { openAlertDialog, paragraph, iconParagraph, linkParagraph } =
		window.vkbmGuardDialog;
	const i18n = config.i18n || {};

	/**
	 * post-95 のような tr[id] から投稿IDを取り出す。
	 *
	 * @param {Element} el 起点となる要素。
	 * @return {number} 投稿ID。見つからなければ0。
	 */
	function getPostIdFromElement( el ) {
		const row = el.closest( 'tr[id^="post-"]' );
		if ( ! row ) {
			return 0;
		}
		const match = /^post-(\d+)$/.exec( row.id );
		return match ? parseInt( match[ 1 ], 10 ) : 0;
	}

	/**
	 * サーバーへ Ajax で対応中/紐づく予約の状況を問い合わせる。
	 *
	 * @param {number[]} ids 確認対象のリソース投稿ID一覧。
	 * @return {Promise<Array<Object>>} 各IDの判定結果
	 *   （id, name, activeCount, hasBookings, bookingsUrl（全ステータス）, activeBookingsUrl（対応中のみ））。
	 */
	function fetchCheck( ids ) {
		if ( ! config.ajaxUrl || ! window.fetch || ! ids.length ) {
			return Promise.resolve( [] );
		}

		const body = new URLSearchParams();
		body.set( 'action', config.action || 'vkbm_resource_delete_check' );
		body.set( 'nonce', config.nonce || '' );
		ids.forEach( function ( id ) {
			body.append( 'ids[]', String( id ) );
		} );

		return window
			.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded',
				},
				body: body.toString(),
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP error ' + response.status );
				}
				return response.json();
			} )
			.then( function ( json ) {
				if (
					json &&
					json.success &&
					json.data &&
					Array.isArray( json.data.items )
				) {
					return json.data.items;
				}
				return [];
			} )
			.catch( function ( error ) {
				// eslint-disable-next-line no-console
				console.error( error );
				// 事前チェックに失敗した場合、ここで機能を止めない
				// （サーバー側 pre_trash_post / pre_delete_post が最終防衛線のため）。
				return [];
			} );
	}

	/**
	 * 個別のゴミ箱移動: 警告ダイアログを表示し、続行なら元のリンクへ遷移する。
	 *
	 * @param {Element} triggerEl 起点要素。
	 * @param {Object}  item      Ajax 結果1件。
	 * @param {string}  href      元のリンク先。
	 */
	function showTrashWarningDialog( triggerEl, item, href ) {
		const body = [
			iconParagraph(
				(
					item.activeCountLabel ||
					i18n.warningBodyCount ||
					''
				).replace( '%d', String( item.activeCount ) ),
				'dashicons-warning'
			),
			paragraph( i18n.warningBodyDetail || '' ),
			paragraph( i18n.warningAlternative || '' ),
			...( i18n.warningReassign
				? [ paragraph( i18n.warningReassign ) ]
				: [] ),
			linkParagraph(
				item.activeBookingsUrl,
				i18n.checkBookingsLink || ''
			),
		];

		if ( item.editUrl ) {
			body.push( linkParagraph( item.editUrl, i18n.editLink ) );
		}

		openAlertDialog( {
			title: i18n.warningTitle || '',
			bodyElements: body,
			triggerEl,
			actions: [
				{
					label: i18n.cancel || '',
					isPrimary: false,
					onClick: null,
				},
				{
					label: i18n.proceedTrash || '',
					isPrimary: true,
					onClick() {
						window.location.href = href;
					},
				},
			],
		} );
	}

	/**
	 * 個別の完全削除: ブロックダイアログを表示する（「それでも削除する」ボタンは置かない）。
	 *
	 * @param {Element} triggerEl 起点要素。
	 * @param {Object}  item      Ajax 結果1件。
	 */
	function showDeleteBlockedDialog( triggerEl, item ) {
		const body = [
			iconParagraph( i18n.blockBody || '', 'dashicons-dismiss' ),
			// 予約一覧の「予約ステータス」列はゴミ箱へ移しても書き換わらないため、リンク先に
			// ゴミ箱内の予約が元のステータス表示のまま混ざって並ぶことを別段落で明示する
			// （植草レビュー指摘・issue #262）。
			paragraph( i18n.blockBodyTrashNote || '' ),
			linkParagraph( item.bookingsUrl, i18n.checkLinkedLink || '' ),
		];

		openAlertDialog( {
			title: i18n.blockTitle || '',
			bodyElements: body,
			triggerEl,
			actions: [
				{
					label: i18n.close || '',
					isPrimary: true,
					onClick: null,
				},
			],
		} );
	}

	/**
	 * 一括のゴミ箱移動: 対象一覧をまとめた警告ダイアログを表示し、続行ならフォーム送信を継続する。
	 *
	 * @param {Element}                         triggerEl 起点要素（Apply ボタン）。
	 * @param {Object[]}                        items     対応中の予約があるリソースの一覧。
	 * @param {(...args: unknown[]) => unknown} onProceed 「続行」時に呼ぶコールバック。
	 */
	function showBulkTrashWarningDialog( triggerEl, items, onProceed ) {
		const list = document.createElement( 'ul' );
		list.className = 'vkbm-guard-dialog__list';
		items.forEach( function ( item ) {
			const li = document.createElement( 'li' );
			li.textContent =
				item.activeBookingsLabel ||
				item.name +
					' — ' +
					(
						item.activeCountLabel ||
						i18n.warningBodyCount ||
						''
					).replace( '%d', String( item.activeCount ) );
			if ( item.editUrl ) {
				li.appendChild(
					linkParagraph(
						item.activeBookingsUrl,
						i18n.checkBookingsLink
					)
				);
				li.appendChild( linkParagraph( item.editUrl, i18n.editLink ) );
			}
			list.appendChild( li );
		} );

		const bodyWrap = document.createElement( 'div' );
		bodyWrap.appendChild( list );

		const title = (
			items[ 0 ].bulkWarningTitle ||
			i18n.bulkWarningTitleTemplate ||
			''
		).replace( '%d', String( items.length ) );

		const body = [
			iconParagraph( '', 'dashicons-warning' ),
			bodyWrap,
			...( config.showDetailInBulkDialog
				? [ paragraph( i18n.warningBodyDetail ) ]
				: [] ),
			paragraph( i18n.warningAlternative || '' ),
			...( i18n.warningReassign
				? [ paragraph( i18n.warningReassign ) ]
				: [] ),
		];

		openAlertDialog( {
			title,
			bodyElements: body,
			triggerEl,
			actions: [
				{
					label: i18n.cancel || '',
					isPrimary: false,
					onClick: null,
				},
				{
					label: i18n.proceedTrash || '',
					isPrimary: true,
					onClick: onProceed,
				},
			],
		} );
	}

	/**
	 * 一覧画面（trash/delete の行アクション）の初期化。
	 */
	function initListRowActions() {
		const list = document.getElementById( 'the-list' );
		if ( ! list ) {
			return;
		}

		list.addEventListener( 'click', function ( event ) {
			const trashLink = event.target.closest( '.row-actions .trash > a' );
			const deleteLink = event.target.closest(
				'.row-actions .delete > a'
			);

			if ( ! trashLink && ! deleteLink ) {
				return;
			}

			const link = trashLink || deleteLink;
			const postId = getPostIdFromElement( link );
			if ( ! postId ) {
				return;
			}

			event.preventDefault();
			const href = link.href;

			fetchCheck( [ postId ] ).then( function ( items ) {
				const item = items[ 0 ];
				if ( ! item ) {
					window.location.href = href;
					return;
				}

				if ( trashLink ) {
					if ( item.activeCount > 0 ) {
						showTrashWarningDialog( link, item, href );
					} else {
						window.location.href = href;
					}
					return;
				}

				if ( item.hasBookings ) {
					showDeleteBlockedDialog( link, item );
				} else {
					window.location.href = href;
				}
			} );
		} );
	}

	/**
	 * 単一編集画面（投稿ステータスボックスの「ゴミ箱へ移動」「完全に削除」）の初期化。
	 */
	function initSingleEditScreen() {
		const link = document.querySelector( '#submitdiv .submitdelete' );
		if ( ! link ) {
			return;
		}

		const postIdField = document.getElementById( 'post_ID' );
		const postId = postIdField ? parseInt( postIdField.value, 10 ) : 0;
		if ( ! postId ) {
			return;
		}

		const isDelete = /[?&]action=delete\b/.test( link.href );
		const isTrash = /[?&]action=trash\b/.test( link.href );
		if ( ! isDelete && ! isTrash ) {
			return;
		}

		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			const href = link.href;

			fetchCheck( [ postId ] ).then( function ( items ) {
				const item = items[ 0 ];
				if ( ! item ) {
					window.location.href = href;
					return;
				}

				if ( isTrash ) {
					if ( item.activeCount > 0 ) {
						showTrashWarningDialog( link, item, href );
					} else {
						window.location.href = href;
					}
					return;
				}

				if ( item.hasBookings ) {
					showDeleteBlockedDialog( link, item );
				} else {
					window.location.href = href;
				}
			} );
		} );
	}

	/**
	 * 一覧画面の一括「ゴミ箱へ移動」の初期化。
	 *
	 * 一括の完全削除・「ゴミ箱を空にする」は事前ダイアログでは介入しない
	 * （サーバー側の pre_delete_post がスキップし、実行後の通知でまとめて知らせる仕様のため）。
	 */
	function initBulkTrash() {
		const form = document.getElementById( 'posts-filter' );
		if ( ! form ) {
			return;
		}

		let bypassNextSubmit = false;

		form.addEventListener( 'submit', function ( event ) {
			if ( bypassNextSubmit ) {
				bypassNextSubmit = false;
				return;
			}

			// 「ゴミ箱を空にする」ボタン（name="delete_all2"）はサーバー側の事後通知に任せる。
			const submitter = event.submitter;
			if ( submitter && submitter.name === 'delete_all2' ) {
				return;
			}

			const top = document.getElementById( 'bulk-action-selector-top' );
			const bottom = document.getElementById(
				'bulk-action-selector-bottom'
			);
			const actionValue =
				top && top.value !== '-1'
					? top.value
					: bottom
					? bottom.value
					: '-1';

			if ( 'trash' !== actionValue ) {
				return;
			}

			const checked = Array.prototype.slice
				.call( form.querySelectorAll( 'input[name="post[]"]:checked' ) )
				.map( function ( input ) {
					return parseInt( input.value, 10 );
				} )
				.filter( Boolean );

			if ( ! checked.length ) {
				return;
			}

			event.preventDefault();

			fetchCheck( checked ).then( function ( items ) {
				const withBookings = items.filter( function ( item ) {
					return item.activeCount > 0;
				} );

				const resubmit = function () {
					bypassNextSubmit = true;
					if ( form.requestSubmit ) {
						form.requestSubmit( submitter || undefined );
					} else {
						form.submit();
					}
				};

				if ( ! withBookings.length ) {
					resubmit();
					return;
				}

				showBulkTrashWarningDialog(
					submitter || form,
					withBookings,
					resubmit
				);
			} );
		} );
	}

	function init() {
		initListRowActions();
		if ( ! config.listOnly ) {
			initSingleEditScreen();
		}
		initBulkTrash();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
};
