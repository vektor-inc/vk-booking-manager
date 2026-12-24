<?php
/**
 * 会員本人だけのチケット状況取得。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

/** 個別の残数を公開コンテンツから分離する。 */
class Ticket_Status_Controller {
	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/** 状況取得と公開の目印を登録する。 @return void */
	public function routes(): void {
		register_rest_route(
			'vkbm/v1',
			'/ticket-status',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return is_user_logged_in(); },
				'callback'            => array( $this, 'status' ),
				'args'                => array(
					'menu_id' => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
					'date'    => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			'vkbm/v1',
			'/ticket-members',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return Ticket_Grants::can_manage(); },
				'callback'            => static function ( $request ) {
					$search = \VKBookingManager\Bookings\Reserver_Search::search( sanitize_text_field( (string) $request['search'] ) );
					$members = array_filter(
						$search['users'],
						static function ( $row ) {
							return Ticket_Grants::eligible( (int) $row['id'] );
						}
					);
					foreach ( $members as &$member ) {
						$member['ticket_url'] = Ticket_Admin::url( (int) $member['id'] );
						$member['phone'] = (string) get_user_meta( $member['id'], 'phone_number', true );
					}
					$response = new \WP_REST_Response( array_values( $members ) );
					$response->header( 'X-VKBM-Has-More', $search['has_more'] ? '1' : '0' );
					$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
					$response->header( 'Vary', 'Cookie' );
					return $response;
				},
			)
		);

		register_rest_field(
			'vkbm_service_menu',
			'ticket_required',
			array(
				'get_callback' => static function ( $post ) {
					return (bool) Ticket_Types::required_types( (int) $post['id'] ); },
				'schema'       => array(
					'type'     => 'boolean',
					'readonly' => true,
					'context'  => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * 本人の残数だけを返す。エラーもキャッシュしない。
	 *
	 * @param \WP_REST_Request $request リクエスト。
	 * @return \WP_REST_Response 状況。
	 */
	public function status( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! is_user_logged_in() ) {
			$result = Ticket_Booking::error( 'login_required' );
		} else {
			$member = absint( $request['member_id'] ?? get_current_user_id() );
			$menu   = (int) $request['menu_id'];
			$day    = ! empty( $request['date'] ) ? (string) $request['date'] : current_datetime()->format( 'Y-m-d' );
			if ( ! Ticket_Types::required_types( $menu ) ) {
				$result = array();
			} else {
				$proxy  = current_user_can( \VKBookingManager\Capabilities\Capabilities::MANAGE_RESERVATIONS ) || get_current_user_id() !== $member;
				$result = $proxy ? Ticket_Staff_Booking::proxy_member( $member ) : $member;
				if ( ! is_wp_error( $result ) ) {
					$result = Ticket_Booking::select( $member, $menu, $day );
				}
			}
		}
		$data = is_wp_error( $result ) ? array(
			'code'    => $result->get_error_code(),
			'message' => $result->get_error_message(),
			'data'    => $result->get_error_data(),
		) : array( 'required' => (bool) $result );
		if ( ! is_wp_error( $result ) && $result ) {
			$data += array(
				'ticket'          => $result['grant']['name'],
				'remaining_after' => $result['remaining'],
				'expires_on'      => $result['expires_on'],
				'month'           => 'monthly' === $result['grant']['grant_mode'] ? substr( $day, 0, 7 ) : null,
			);
		}
		$response = new \WP_REST_Response( $data, is_wp_error( $result ) ? (int) ( $result->get_error_data()['status'] ?? 400 ) : 200 );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Vary', 'Cookie' );
		return $response;
	}
}
