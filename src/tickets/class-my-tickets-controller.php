<?php
/**
 * マイページ向けの本人専用チケット取得。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

/** 画面に必要な情報だけを本人へ返す。 */
class My_Tickets_Controller {

	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'private_response' ), 10, 3 );
	}

	/** 本人専用の取得経路を登録する。 @return void */
	public function routes(): void {
		register_rest_route(
			'vkbm/v1',
			'/my-tickets',
			array(
				'methods'             => 'GET',
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
				'callback'            => array( $this, 'get_tickets' ),
			)
		);
	}

	/**
	 * 認証エラーを含む応答を共有キャッシュから除く。
	 *
	 * @param \WP_REST_Response $response 応答。
	 * @param \WP_REST_Server   $server サーバー。
	 * @param \WP_REST_Request  $request リクエスト。
	 * @return \WP_REST_Response 応答。
	 */
	public function private_response( $response, $server, $request ) {
		if ( '/vkbm/v1/my-tickets' === $request->get_route() ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'Vary', 'Cookie' );
		}
		return $response;
	}

	/**
	 * ログイン中の本人の表示対象を返す。会員IDは入力から受け取らない。
	 *
	 * @return \WP_REST_Response|\WP_Error チケット一覧または取得失敗。
	 */
	public function get_tickets() {
		if ( ! Ticket_Grants::eligible( get_current_user_id() ) ) {
			return new \WP_Error( 'ticket_member_required', __( 'This action is not available for this account.', 'vk-booking-manager' ), array( 'status' => 403 ) );
		}
		if ( ! Ticket_Store::ready() ) {
			return new \WP_Error( 'ticket_unavailable', __( 'Could not load ticket information.', 'vk-booking-manager' ), array( 'status' => 503 ) );
		}
		$grants = ( new Ticket_Grants() )->for_users( array( get_current_user_id() ) );
		return new \WP_REST_Response( self::items( $grants, current_datetime()->format( 'Y-m-d' ) ) );
	}

	/**
	 * 表示対象の選別・期間の残数取得・並び替えを行う。
	 *
	 * @param array  $grants 記録込みの付与。
	 * @param string $day サイトの判定日。
	 * @return array 公開可能な表示項目。
	 */
	public static function items( array $grants, string $day ): array {
		$items = array();
		$next  = Ticket_Grants::date( $day )->modify( 'first day of next month' )->format( 'Y-m-d' );
		foreach ( $grants as $grant ) {
			$balance = Ticket_Grants::balance( $grant, $day );
			if ( in_array( $balance['state'], array( 'expired', 'ended', 'cancelled' ), true ) ) {
				continue;
			}
			$scheduled = 'scheduled' === $balance['state'];
			$monthly   = 'monthly' === $grant['grant_mode'];
			$expires   = $monthly ? null : $grant['ends_on'];
			$periods   = array();
			// 開始前は残数を公開せず、受け放題は期間を重複させない。
			if ( ! $scheduled ) {
				$periods[] = array(
					'month'     => $monthly && null !== $grant['uses'] ? substr( $day, 0, 7 ) : null,
					'remaining' => $balance['remaining'],
				);
				if ( $monthly && null !== $grant['uses'] && ( ! $grant['ends_on'] || $next <= $grant['ends_on'] ) ) {
					$periods[] = array(
						'month'     => substr( $next, 0, 7 ),
						'remaining' => Ticket_Grants::balance( $grant, $next )['remaining'],
					);
				}
			}
			$deadline = $monthly ? min( Ticket_Grants::date( $day )->format( 'Y-m-t' ), $grant['ends_on'] ? $grant['ends_on'] : '9999-12-31' ) : $expires;
			$items[]  = array(
				'id'         => (int) $grant['id'],
				'name'       => $grant['name'],
				'state'      => $balance['state'],
				'starts_on'  => $grant['starts_on'],
				'expires_on' => $expires,
				'ends_on'    => $monthly ? $grant['ends_on'] : null,
				'granted_on' => null,
				'periods'    => $periods,
				// 並び替え専用の値は、返す前に取り除く。
				'_order'     => array( $scheduled ? 3 : ( 'empty' === $balance['state'] ? 2 : ( null === $grant['uses'] ? 0 : 1 ) ), $scheduled ? $grant['starts_on'] : $deadline, $grant['created_at'], (int) $grant['id'] ),
				'_granted'   => $monthly ? wp_date( 'Y-m-d', strtotime( $grant['created_at'] . ' UTC' ) ) : $grant['starts_on'],
			);
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return $a['_order'] <=> $b['_order'];
			}
		);
		// 同名かつ同じ期限の付与だけ、付与日を添えて区別する。
		$counts = array_count_values(
			array_map(
				static function ( $item ) {
					return wp_json_encode( array( $item['name'], $item['expires_on'], $item['ends_on'] ) );
				},
				$items
			)
		);
		foreach ( $items as &$item ) {
			$key = wp_json_encode( array( $item['name'], $item['expires_on'], $item['ends_on'] ) );
			if ( $counts[ $key ] > 1 ) {
				$item['granted_on'] = $item['_granted'];
			}
			unset( $item['_order'], $item['_granted'] );
		}
		return $items;
	}
}
