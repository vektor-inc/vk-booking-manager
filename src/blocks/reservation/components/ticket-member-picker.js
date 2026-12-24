import { useEffect, useState, useRef } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * 代理予約の会員と、選択した予約日に使うチケットを確認する。
 *
 * @param {Object}                props          表示に必要な予約データ。
 * @param {number}                props.menuId   メニュー。
 * @param {string}                props.date     予約日。
 * @param {function(Object):void} props.onSelect 選択時の処理。
 * @return {JSX.Element} 会員選択。
 */
export function TicketMemberPicker( { menuId, date, onSelect } ) {
	const selectionRef = useRef( null );
	const [ searching, setSearching ] = useState( false );
	const [ hasMore, setHasMore ] = useState( false );
	const [ searched, setSearched ] = useState( false );
	const [ warning, setWarning ] = useState( false );
	const [ search, setSearch ] = useState( '' );
	const [ members, setMembers ] = useState( [] );
	const [ member, setMember ] = useState( null );
	const [ message, setMessage ] = useState( '' );
	const [ refresh, setRefresh ] = useState( 0 );
	useEffect( () => {
		let active = true;
		setMembers( [] );
		setSearched( false );
		setHasMore( false );
		setSearching( search.trim().length >= 2 );
		if ( search.trim().length < 2 ) {
			return () => {
				active = false;
			};
		}
		const timer = setTimeout( () => {
			apiFetch( {
				parse: false,
				path: `/vkbm/v1/ticket-members?search=${ encodeURIComponent(
					search
				) }`,
			} )
				.then( async ( response ) => {
					const result = await response.json();
					if ( ! response.ok ) {
						throw new Error();
					}
					if ( active ) {
						setHasMore(
							response.headers.get( 'X-VKBM-Has-More' ) === '1'
						);
						setMembers( result );
						setSearching( false );
						setSearched( true );
					}
				} )
				.catch( () => {
					if ( active ) {
						setSearching( false );
						setMessage(
							__(
								'Could not load ticket information.',
								'vk-booking-manager'
							)
						);
					}
				} );
		}, 250 );
		return () => {
			active = false;
			clearTimeout( timer );
		};
	}, [ search ] );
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
		setWarning( false );
		setMessage(
			member
				? __( 'Loading ticket information…', 'vk-booking-manager' )
				: ''
		);
		if ( member ) {
			const params = new URLSearchParams( {
				member_id: member.id,
				menu_id: menuId,
				date,
			} );
			apiFetch( { path: `/vkbm/v1/ticket-status?${ params }` } )
				.then( ( result ) => {
					if ( active ) {
						setMessage(
							sprintf(
								/* translators: 1: チケット名、2: 予約後の残り回数。 */
								__( '%1$s: %2$s', 'vk-booking-manager' ),
								result.ticket,
								result.remaining_after === null
									? __( 'Unlimited', 'vk-booking-manager' )
									: sprintf(
											__(
												'%d uses remaining after this reservation',
												'vk-booking-manager'
											),
											result.remaining_after
									  )
							)
						);
					}
				} )
				.catch( ( error ) => {
					if ( active ) {
						setWarning( true );
						setMessage(
							error.code === 'ticket_no_ticket'
								? [
										__(
											'This member has no ticket for this menu.',
											'vk-booking-manager'
										),
										__(
											'Grant a ticket in Member tickets.',
											'vk-booking-manager'
										),
								  ].join( ' ' )
								: error.code === 'ticket_empty'
								? [
										__(
											'This member has no available ticket uses.',
											'vk-booking-manager'
										),
										__(
											'Add uses or choose another date.',
											'vk-booking-manager'
										),
								  ].join( ' ' )
								: error.message ||
								  __(
										'Could not load ticket information.',
										'vk-booking-manager'
								  )
						);
					}
				} );
		}
		return () => {
			active = false;
		};
	}, [ member, menuId, date, refresh ] );
	return (
		<div className="vkbm-confirm__admin-field vkbm-ticket-member-picker">
			<label htmlFor="vkbm-ticket-member">
				{ __(
					'Member whose ticket will be used (required)',
					'vk-booking-manager'
				) }
			</label>
			<input
				id="vkbm-ticket-member"
				type="search"
				value={ search }
				onChange={ ( event ) => {
					setSearch( event.target.value );
					setMessage( '' );
					setMember( null );
					onSelect( null );
				} }
			/>
			<p
				role="status"
				hidden={
					!! member ||
					( ! hasMore &&
						search.trim().length >= 2 &&
						! searching &&
						! searched )
				}
			>
				{ hasMore &&
					__(
						'More members match; please refine your search.',
						'vk-booking-manager'
					) }{ ' ' }
				{ search.trim().length < 2
					? __(
							'Enter at least two characters to search.',
							'vk-booking-manager'
					  )
					: searching
					? __( 'Searching…', 'vk-booking-manager' )
					: searched
					? members.length === 0
						? __( 'No members found.', 'vk-booking-manager' )
						: sprintf(
								__(
									'%d members found; refine your search if needed.',
									'vk-booking-manager'
								),
								members.length
						  )
					: '' }
			</p>
			{ members.length > 0 && (
				<ul>
					{ members.map( ( item ) => (
						<li key={ item.id }>
							<button
								type="button"
								className="vkbm-button vkbm-button__link"
								onClick={ () => {
									setMember( item );
									setSearched( false );
									setHasMore( false );
									setMembers( [] );
									onSelect( item );
									setTimeout(
										() => selectionRef.current?.focus(),
										0
									);
								} }
							>
								{ item.label } ({ item.email })
							</button>
						</li>
					) ) }
				</ul>
			) }
			{ member && (
				<p
					className="vkbm-confirm__admin-field-help"
					ref={ selectionRef }
					tabIndex={ -1 }
				>
					{ member.label } ({ member.email })
				</p>
			) }
			{ member?.ticket_url && (
				<p className="vkbm-confirm__admin-field-help">
					<a
						href={ member.ticket_url }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Member tickets', 'vk-booking-manager' ) }
					</a>
				</p>
			) }
			{ message && (
				<div
					className={ `vkbm-alert vkbm-alert__${
						warning ? 'warning' : 'info'
					}` }
					role="status"
				>
					{ message }
				</div>
			) }
		</div>
	);
}
