<?php
/**
 * 予約者の照合条件を共有する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Bookings;

use VKBookingManager\Capabilities\Capabilities;

/**
 * サイト所属ユーザーの姓名・連絡先を照合する。
 */
class Reserver_Matcher {

	/** 検索キーワードの最大文字数。 */
	public const MAX_KEYWORD_LENGTH = 100;

	/** ふりがなの保存キー。 */
	public const META_KANA_NAME = 'vkbm_kana_name';

	/**
	 * キーワードの空白を除去して長さを制限する。
	 *
	 * @param string $keyword 検索キーワード。
	 * @return string 比較用キーワード。
	 */
	public static function normalize_keyword( string $keyword ): string {
		$keyword = (string) preg_replace( '/[\s\x{3000}]+/u', '', $keyword );
		return mb_substr( $keyword, 0, self::MAX_KEYWORD_LENGTH );
	}

	/**
	 * 姓名・表示名・ふりがな・連絡先の共通照合条件を返す。
	 *
	 * @param string $keyword 検索語。
	 * @param string $users 固定のユーザーテーブル名または別名。
	 * @return string 準備済みのSQL条件。
	 */
	public static function matching_sql( string $keyword, string $users = 'users' ): string {
		global $wpdb;
		$like    = '%' . $wpdb->esc_like( self::normalize_keyword( $keyword ) ) . '%';
		$last    = self::strip_spaces_sql( "COALESCE(ln.meta_value, '')" );
		$first   = self::strip_spaces_sql( "COALESCE(fn.meta_value, '')" );
		$display = self::strip_spaces_sql( $users . '.display_name' );
		$kana    = self::strip_spaces_sql( "COALESCE(kn.meta_value, '')" );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 呼び出し元の固定テーブル名と列式だけを使う。
		return $wpdb->prepare(
			"({$users}.user_login LIKE %s OR {$users}.user_email LIKE %s OR {$display} LIKE %s OR EXISTS (
			SELECT 1 FROM {$wpdb->users} matched
			LEFT JOIN {$wpdb->usermeta} ln ON ln.user_id = matched.ID AND ln.meta_key = 'last_name'
			LEFT JOIN {$wpdb->usermeta} fn ON fn.user_id = matched.ID AND fn.meta_key = 'first_name'
			LEFT JOIN {$wpdb->usermeta} kn ON kn.user_id = matched.ID AND kn.meta_key = 'vkbm_kana_name'
			WHERE matched.ID = {$users}.ID AND ({$last} LIKE %s OR {$first} LIKE %s OR {$kana} LIKE %s OR CONCAT({$last}, {$first}) LIKE %s OR CONCAT({$first}, {$last}) LIKE %s)))",
			$like,
			$like,
			$like,
			$like,
			$like,
			$like,
			$like,
			$like
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * 現在のサイトでロールを持つ会員かを判定する。
	 *
	 * @param \WP_User $user 予約者。
	 * @return bool
	 */
	public static function is_site_member( \WP_User $user ): bool {
		return $user->exists() && ! empty( $user->roles );
	}

	/**
	 * 予約者が表示・検索時点で予約管理権限を持つスタッフか判定する。
	 *
	 * @param \WP_User $user 予約者。
	 * @return bool
	 */
	public static function is_staff( \WP_User $user ): bool {
		return user_can( $user, Capabilities::MANAGE_RESERVATIONS );
	}

	/**
	 * 一致したユーザーIDを表示名順に取得する。
	 *
	 * @param string $needle 空白を除いたキーワード。
	 * @param int    $limit  取得する最大件数。
	 * @param bool   $booking_accounts_only 一覧用にロールのある会員だけを対象とし、予約管理者を除外するか。
	 * @return array<int, int>
	 */
	public static function find_user_ids( string $needle, int $limit, bool $booking_accounts_only = false ): array {
		$needle = self::normalize_keyword( $needle );
		if ( '' === $needle || $limit < 1 ) {
			return array();
		}
		global $wpdb;

		$condition = self::matching_sql( $needle );

		// このサイトで権限（ロール）を持つユーザーだけを対象にする（旧プルダウンの「全ロール」と同じ範囲。マルチサイトではこのサイトの所属ユーザーに絞られる）。
		$site_join   = "INNER JOIN {$wpdb->usermeta} AS site_caps ON site_caps.user_id = users.ID AND site_caps.meta_key = %s AND site_caps.meta_value <> 'a:0:{}'";
		$site_params = array( $wpdb->get_blog_prefix() . 'capabilities' );

		// 姓名は「姓+名」「名+姓」のどちらの並びでも、空白の有無を問わず一致させる。
		$sql = "SELECT users.ID FROM {$wpdb->users} AS users
			{$site_join}
			WHERE __MATCHING__
			GROUP BY users.ID, users.display_name
			ORDER BY users.display_name ASC, users.ID ASC
			LIMIT %d OFFSET %d";

		// 一覧用の会員条件を適用してから上限を判定するため、候補を一定件数ずつ読む。
		$matched = array();
		$offset  = 0;
		do {
			$params = array_merge( $site_params, array( $limit, $offset ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 固定のSQL式とプレースホルダーで照合する。
			$ids   = $wpdb->get_col( str_replace( '__MATCHING__', $condition, $wpdb->prepare( $sql, $params ) ) );
			$users = empty( $ids ) ? array() : get_users(
				array(
					'include'     => $ids,
					'orderby'     => 'include',
					'count_total' => false,
				)
			);
			foreach ( $users as $user ) {
				if ( ! $booking_accounts_only || ( self::is_site_member( $user ) && ! self::is_staff( $user ) ) ) {
					$matched[] = absint( $user->ID );
					if ( count( $matched ) >= $limit ) {
						return $matched;
					}
				}
			}
			$offset     += $limit;
			$batch_count = count( $ids );
		} while ( $batch_count === $limit );

		return $matched;
	}

	/**
	 * 列から半角・全角の空白を取り除く SQL の式を返す。
	 *
	 * @param string $column 固定の列名（入力値を渡さないこと）。
	 * @return string
	 */
	private static function strip_spaces_sql( string $column ): string {
		return "REPLACE( REPLACE( {$column}, ' ', '' ), '　', '' )";
	}
}
