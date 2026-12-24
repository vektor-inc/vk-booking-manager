<?php
/**
 * チケットの種類の登録と管理画面。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );
namespace VKBookingManager\Tickets;

use VKBookingManager\PostTypes\Service_Menu_Post_Type;

/** チケットの条件を予約処理から独立して管理する。 */
class Ticket_Types {
	public const POST_TYPE  = 'vkbm_ticket_type';
	public const META_KEY   = '_vkbm_ticket_type_rules';
	public const CAPABILITY = 'vkbm_manage_service_menus';

	/**
	 * 登録済みの対象種類を返す。付与停止は予約の条件を解除しない。
	 *
	 * @param int $menu_id メニューID。
	 * @return int[] 種類ID。
	 */
	public static function required_types( int $menu_id ): array {
		if ( ! (int) wp_count_posts( self::POST_TYPE )->publish || \VKBookingManager\Common\Lodging_Price::is_applicable( $menu_id ) ) {
			return array();
		}
		$types = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		);
		$ids   = array();
		foreach ( $types as $type ) {
			$rules = get_post_meta( $type->ID, self::META_KEY, true );
			if ( in_array( $menu_id, array_map( 'intval', $rules['menu_ids'] ?? array() ), true ) ) {
				$ids[] = (int) $type->ID;
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * 保存前に検証した条件。
	 *
	 * @var array
	 */
	private $validated = array();

	/**
	 * 保存中の種類ロック。
	 *
	 * @var array
	 */
	private $edit_locks = array();

	/**
	 * 保存失敗とリダイレクトの受け渡し。
	 *
	 * @var array
	 */
	private $failures = array();

	/**
	 * 同じ画面の名前と2つの箱で共有する入力値。
	 *
	 * @var array
	 */
	private $form_values = array();

	/** フックを登録する。 @return void */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( $this, 'add_meta_boxes' ) );
		add_filter( 'wp_insert_post_data', array( $this, 'filter_post_data' ), 99, 2 );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'edit_form_after_title', array( $this, 'render_name' ) );
		add_action( 'all_admin_notices', array( $this, 'empty_list' ) );
		add_filter( 'redirect_post_location', array( $this, 'redirect' ), 99, 2 );
		add_filter( 'post_updated_messages', array( $this, 'messages' ) );
		add_filter( 'bulk_post_updated_messages', array( $this, 'bulk_messages' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( $this, 'bulk_actions' ) );
	}

	/** 投稿タイプを登録する。 @return void */
	public function register_post_type(): void {
		$caps = array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts' ), self::CAPABILITY );
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'       => array(
					'name'               => __( 'Ticket types', 'vk-booking-manager' ),
					'singular_name'      => __( 'Ticket type', 'vk-booking-manager' ),
					'add_new_item'       => __( 'Add ticket type', 'vk-booking-manager' ),
					'edit_item'          => __( 'Edit ticket type', 'vk-booking-manager' ),
					'not_found'          => __( 'No ticket types found.', 'vk-booking-manager' ),
					'not_found_in_trash' => __( 'No ticket types found in Trash.', 'vk-booking-manager' ),
					'search_items'       => __( 'Search ticket types', 'vk-booking-manager' ),
					'add_new'            => __( 'Add ticket type', 'vk-booking-manager' ),
					'all_items'          => __( 'Ticket types', 'vk-booking-manager' ),
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => false,
				'show_in_menu' => 'edit.php?post_type=vkbm_service_menu',
				'supports'     => false,
				'capabilities' => $caps,
				'map_meta_cap' => false,
				'can_export'   => false,
				'rewrite'      => false,
			)
		);
	}

	/** 事業者の追加画面にも明示的に権限を割り当てる。 @return void */
	public function register_menu(): void {
		add_submenu_page( 'edit.php?post_type=vkbm_service_menu', __( 'Add ticket type', 'vk-booking-manager' ), __( 'Add ticket type', 'vk-booking-manager' ), self::CAPABILITY, 'post-new.php?post_type=' . self::POST_TYPE );
	}

	/**
	 * 条件を検証し、正規化する。
	 *
	 * @param mixed $input 入力条件。
	 * @param array $previous 保存済み条件。
	 * @return array|\WP_Error 正規化した条件または欄別エラー。
	 */
	public static function validate( $input, array $previous = array() ) {
		$errors = new \WP_Error();
		if ( ! is_array( $input ) ) {
			$input = array();
		}
		$mode = $input['grant_mode'] ?? '';
		if ( ! in_array( $mode, array( 'monthly', 'once' ), true ) ) {
			$errors->add( 'grant_mode', __( 'Choose how uses are granted.', 'vk-booking-manager' ) );
		}
		$uses = array_key_exists( 'uses', $input ) ? $input['uses'] : '';
		if ( null !== $uses && ! self::positive_integer( $uses, 9999 ) ) {
			$errors->add( 'uses', __( 'Enter a number of uses from 1 to 9999.', 'vk-booking-manager' ) );
		}
		$value = $input['validity_value'] ?? '';
		$unit  = $input['validity_unit'] ?? '';
		if ( 'once' === $mode && ( ! self::positive_integer( $value, 9999 ) || ! in_array( $unit, array( 'months', 'days' ), true ) ) ) {
			$errors->add( 'validity_value', __( 'Enter a validity period from 1 to 9999.', 'vk-booking-manager' ) );
		}
		$ids        = $input['menu_ids'] ?? array();
		$normalized = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( ! self::positive_integer( $id, PHP_INT_MAX ) ) {
				/* translators: %s: 店舗が設定したメニューの呼び方。 */
				$errors->add( 'menu_ids', vkbm_get_admin_menu_label_text( __( 'Select at least one service menu.', 'vk-booking-manager' ), __( 'Select at least one %s.', 'vk-booking-manager' ) ) );
				continue;
			}
			$id = (int) $id;
			// 既存の利用不可IDは保持し、泊プランは共通の判定で拒否する。
			if ( Service_Menu_Post_Type::is_night_unit( $id ) || ( ! self::available_menu( $id ) && ! in_array( $id, $previous['menu_ids'] ?? array(), true ) ) ) {
				/* translators: %s: 店舗が設定したメニューの呼び方。 */
				$errors->add( 'menu_ids', vkbm_get_admin_menu_label_text( __( 'Select an available service menu without overnight stays.', 'vk-booking-manager' ), __( 'Select an available %s without overnight stays.', 'vk-booking-manager' ) ) );
			}
			$normalized[] = $id;
		}
		if ( ! $normalized ) {
			/* translators: %s: 店舗が設定したメニューの呼び方。 */
			$errors->add( 'menu_ids', vkbm_get_admin_menu_label_text( __( 'Select at least one service menu.', 'vk-booking-manager' ), __( 'Select at least one %s.', 'vk-booking-manager' ) ) );
		}
		return $errors->has_errors() ? $errors : array(
			'grant_mode'     => $mode,
			'uses'           => null === $uses ? null : (int) $uses,
			'validity_value' => 'once' === $mode ? (int) $value : null,
			'validity_unit'  => 'once' === $mode ? $unit : null,
			'menu_ids'       => array_values( array_unique( $normalized ) ),
		);
	}

	/**
	 * 正の整数を判定する。
	 *
	 * @param mixed $value 入力値。
	 * @param int   $max 上限。
	 * @return bool 妥当か。
	 */
	private static function positive_integer( $value, int $max ): bool {
		return ( is_int( $value ) || is_string( $value ) ) && preg_match( '/^[1-9][0-9]*$/D', (string) $value ) && (float) $value <= $max;
	}

	/**
	 * 選択可能なメニューか判定する。
	 *
	 * @param int $id メニューID。
	 * @return bool 選択可能か。
	 */
	public static function available_menu( int $id ): bool {
		return Service_Menu_Post_Type::POST_TYPE === get_post_type( $id ) && 'publish' === get_post_status( $id ) && ! Service_Menu_Post_Type::is_night_unit( $id ) && '1' !== (string) get_post_meta( $id, '_vkbm_is_archived', true );
	}

	/**
	 * 保存前に名前と条件を検証する。
	 *
	 * @param array $data 保存予定データ。
	 * @param array $postarr 投稿情報。
	 * @return array 保存データ。
	 */
	public function filter_post_data( array $data, array $postarr ): array {
		if ( self::POST_TYPE !== $data['post_type'] || 'auto-draft' === $data['post_status'] ) {
			return $data;
		}
		$id = (int) ( $postarr['ID'] ?? 0 );
		// 予約の最終照合と、投稿・対象メニューの2段階保存を重ねない。
		if ( $id && ! isset( $this->edit_locks[ $id ] ) ) {
			global $wpdb;
			$lock = Ticket_Grants::lock_name( $id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 接続単位の排他はキャッシュしない。
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
				$old = get_post( $id, ARRAY_A );
				return $old ? array_merge( $data, array_intersect_key( $old, $data ) ) : $data;
			}
			$this->edit_locks[ $id ] = $lock;
		}

		unset( $this->validated[ $id ], $this->failures[ $id ] );
		$previous = get_post_meta( $id, self::META_KEY, true );
		$previous = is_array( $previous ) ? $previous : array();
		// 公開予約・非公開・パスワード保護を持ち込まず、登録済みか下書きに揃える。
		$data['post_password'] = '';
		if ( $data['post_date_gmt'] > current_time( 'mysql', true ) ) {
			$data['post_date']     = current_time( 'mysql' );
			$data['post_date_gmt'] = current_time( 'mysql', true );
		}
		// 編集フォーム以外は保存済み条件を検証し、復元でも有効なら登録済みに戻す。
		if ( ! isset( $_POST['vkbm_ticket_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['vkbm_ticket_nonce'] ) ), 'vkbm_ticket' ) || ! current_user_can( self::CAPABILITY ) ) {
			if ( 'trash' !== $data['post_status'] ) {
				$data['post_status'] = is_wp_error( self::validate( $previous, $previous ) ) || '' === trim( $data['post_title'] ) ? 'draft' : 'publish';
			}
			return $data;
		}
		$input = isset( $_POST['vkbm_ticket'] ) && is_array( $_POST['vkbm_ticket'] ) ? wp_unslash( $_POST['vkbm_ticket'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validate() で型と範囲を検証する。
		if ( isset( $input['unlimited'] ) && '1' === $input['unlimited'] ) {
			$input['uses'] = null;
		}
		$rules  = self::validate( $input, $previous );
		$errors = is_wp_error( $rules ) ? $rules->errors : array();
		if ( '' === trim( $data['post_title'] ) ) {
			$errors['post_title'] = array( __( 'Enter a name.', 'vk-booking-manager' ) );
		}
		if ( $errors ) {
			$this->failures[ $id ] = array(
				'errors' => $errors,
				'input'  => $input,
				'title'  => wp_unslash( $data['post_title'] ),
				'token'  => wp_generate_uuid4(),
			);
			$old                   = get_post( $id );
			$data['post_status']   = $previous && $old && 'publish' === $old->post_status ? 'publish' : 'draft';
			if ( $previous && $old ) {
				$data['post_title'] = wp_slash( $old->post_title );
			}
		} else {
			$this->validated[ $id ] = $rules;
			$data['post_status']    = 'publish';
			delete_transient( $this->error_key( $id ) );
		}
		return $data;
	}

	/**
	 * 検証済み条件だけを保存する。
	 *
	 * @param int $id 投稿ID。
	 * @return void
	 */
	public function save( int $id ): void {
		// 新規のIDが確定してから、投稿ごとに失敗内容を保存する。
		$failed_key = isset( $this->failures[ $id ] ) ? $id : 0;
		if ( isset( $this->failures[ $failed_key ] ) ) {
			$this->failures[ $id ] = $this->failures[ $failed_key ];
			if ( $failed_key !== $id ) {
				unset( $this->failures[ $failed_key ] );
			}
			set_transient( $this->error_key( $id ), $this->failures[ $id ], 300 );
		}
		$key = isset( $this->validated[ $id ] ) ? $id : 0;
		if ( isset( $this->validated[ $key ] ) && ! wp_is_post_autosave( $id ) && ! wp_is_post_revision( $id ) ) {
			update_post_meta( $id, self::META_KEY, $this->validated[ $key ] );
			unset( $this->validated[ $key ] );
		}
		if ( isset( $this->edit_locks[ $id ] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 取得した接続単位のロックを解放する。
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->edit_locks[ $id ] ) );
			unset( $this->edit_locks[ $id ] );
		}
	}

	/** 設定欄を追加する。 @return void */
	public function add_meta_boxes(): void {
		remove_meta_box( 'submitdiv', self::POST_TYPE, 'side' );
		add_meta_box( 'vkbm-ticket-save', __( 'Save', 'vk-booking-manager' ), array( $this, 'render_save' ), self::POST_TYPE, 'side', 'high' );
		add_meta_box( 'vkbm-ticket-settings', __( 'Uses and validity', 'vk-booking-manager' ), array( $this, 'render' ), self::POST_TYPE, 'normal', 'high', array( 'section' => 'rules' ) );
		add_meta_box( 'vkbm-ticket-menus', $this->menu_label(), array( $this, 'render' ), self::POST_TYPE, 'normal', 'default', array( 'section' => 'menus' ) );
	}

	/**
	 * 設定フォームを表示する。
	 *
	 * @param \WP_Post $post 投稿。
	 * @param array    $box 設定箱。
	 * @return void
	 */
	public function render( \WP_Post $post, array $box = array() ): void {
		$values  = $this->get_form_values( $post );
		$rules   = $values['rules'];
		$errors  = $values['errors'];
		$section = $box['args']['section'] ?? 'rules';
		require __DIR__ . '/ticket-type-form.php';
		// 通知と名前・両方の箱を表示した後で、一度きりの復元を終える。
		if ( 'menus' === $section && $this->get_failure( $post->ID ) ) {
			delete_transient( $this->error_key( $post->ID ) );
		}
	}

	/**
	 * 利用者と投稿に限定した一時保存キーを返す。
	 *
	 * @param int $id 投稿ID。
	 * @return string キー。
	 */
	private function error_key( int $id ): string {
		return 'vkbm_ticket_errors_' . get_current_user_id() . '_' . $id;
	}

	/**
	 * 直後のリダイレクト画面だけに失敗内容を返す。
	 *
	 * @param int $id 投稿ID。
	 * @return array 失敗内容または空配列。
	 */
	private function get_failure( int $id ): array {
		$screen = get_current_screen();
		// クエリは表示対象の限定にだけ使い、認証には使わない。
		$requested = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token     = isset( $_GET['vkbm_ticket_error'] ) ? sanitize_text_field( wp_unslash( $_GET['vkbm_ticket_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $screen || 'post' !== $screen->base || self::POST_TYPE !== $screen->post_type || $id <= 0 || $requested !== $id || '' === $token ) {
			return array();
		}
		$failed = get_transient( $this->error_key( $id ) );
		return is_array( $failed ) && hash_equals( $failed['token'], $token ) ? $failed : array();
	}

	/**
	 * 保存失敗時は成功通知を除き、対象投稿の目印を付ける。
	 *
	 * @param string $location 移動先。
	 * @param int    $id 投稿ID。
	 * @return string 移動先。
	 */
	public function redirect( string $location, int $id ): string {
		if ( isset( $this->failures[ $id ] ) ) {
			return add_query_arg( 'vkbm_ticket_error', $this->failures[ $id ]['token'], remove_query_arg( 'message', $location ) );
		}
		return $location;
	}

	/**
	 * 名前と両方の設定箱で使う表示値を返す。
	 *
	 * @param \WP_Post $post 投稿。
	 * @return array 表示値。
	 */
	private function get_form_values( \WP_Post $post ): array {
		if ( isset( $this->form_values[ $post->ID ] ) ) {
			return $this->form_values[ $post->ID ];
		}
		$rules  = get_post_meta( $post->ID, self::META_KEY, true );
		$failed = $this->get_failure( $post->ID );
		$rules  = $failed['input'] ?? ( is_array( $rules ) ? $rules : array() );
		$rules  = array_merge(
			array(
				'grant_mode'     => 'monthly',
				'uses'           => 2,
				'validity_value' => 3,
				'validity_unit'  => 'months',
				'menu_ids'       => array(),
			),
			$rules
		);
		foreach ( array( 'grant_mode', 'uses', 'validity_value', 'validity_unit' ) as $field ) {
			if ( ! is_scalar( $rules[ $field ] ) && null !== $rules[ $field ] ) {
				$rules[ $field ] = '';
			}
		}
		$rules['menu_ids'] = is_array( $rules['menu_ids'] ) ? array_values( array_filter( $rules['menu_ids'], 'is_numeric' ) ) : array();
		if ( '1' === ( $rules['unlimited'] ?? '' ) ) {
			$rules['uses'] = null;
		}
		$this->form_values[ $post->ID ] = array(
			'rules'  => $rules,
			'errors' => $failed['errors'] ?? array(),
			'title'  => $failed['title'] ?? ( 'auto-draft' === $post->post_status ? '' : $post->post_title ),
		);
		return $this->form_values[ $post->ID ];
	}

	/**
	 * 名前を設定箱の外に表示する。
	 *
	 * @param \WP_Post $post 投稿。
	 * @return void
	 */
	public function render_name( \WP_Post $post ): void {
		if ( self::POST_TYPE !== $post->post_type ) {
			return;
		}
		$values = $this->get_form_values( $post );
		wp_nonce_field( 'vkbm_ticket', 'vkbm_ticket_nonce' );
		?>
		<div class="vkbm-ticket-name vkbm-ticket-field">
			<label for="vkbm-ticket-name"><?php esc_html_e( 'Name', 'vk-booking-manager' ); ?></label>
			<input class="large-text" id="vkbm-ticket-name" name="post_title" value="<?php echo esc_attr( $values['title'] ); ?>" required>
			<p class="vkbm-ticket-error" data-error="post_title" <?php echo empty( $values['errors']['post_title'] ) ? 'hidden' : ''; ?>><?php esc_html_e( 'Enter a name.', 'vk-booking-manager' ); ?></p>
		</div>
		<?php
	}

	/**
	 * 状態・保存・標準のゴミ箱リンクを表示する。
	 *
	 * @param \WP_Post $post 投稿。
	 * @return void
	 */
	public function render_save( \WP_Post $post ): void {
		?>
		<?php ( new Ticket_Admin() )->type_status(); ?>
		<div class="vkbm-ticket-status"><?php esc_html_e( 'Status:', 'vk-booking-manager' ); ?> <strong><?php echo esc_html( 'publish' === $post->post_status ? __( 'Registered', 'vk-booking-manager' ) : __( 'Draft', 'vk-booking-manager' ) ); ?></strong></div>
		<div class="vkbm-ticket-save-actions">
			<?php if ( 'auto-draft' !== $post->post_status && current_user_can( 'delete_post', $post->ID ) && empty( Ticket_Grants::active_counts()[ $post->ID ] ) ) : ?>
			<div id="delete-action"><a class="submitdelete deletion" href="<?php echo esc_url( get_delete_post_link( $post->ID ) ); ?>"><?php echo esc_html( EMPTY_TRASH_DAYS ? __( 'Move to Trash', 'vk-booking-manager' ) : __( 'Delete permanently', 'vk-booking-manager' ) ); ?></a></div>
			<?php endif; ?>
			<?php submit_button( __( 'Save', 'vk-booking-manager' ), 'primary', 'save', false, array( 'id' => 'vkbm-ticket-save-button' ) ); ?>
		</div>
		<?php
	}

	/** 状況の案内と当該画面のエラーを表示する。 @return void */
	public function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || self::POST_TYPE !== $screen->post_type ) {
			return;
		}
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $this->get_failure( $id ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Could not save.', 'vk-booking-manager' ) . '</strong> ' . esc_html__( 'Correct the fields below and save again.', 'vk-booking-manager' ) . '</p></div>';
		}
	}

	/**
	 * 下書きを含めて0件の通常一覧かを返す。
	 *
	 * @return bool 初回の空一覧か。
	 */
	public function is_empty_list(): bool {
		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== $screen->base || self::POST_TYPE !== $screen->post_type || ( isset( $_GET['s'] ) && '' !== sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) || ( isset( $_GET['post_status'] ) && ! in_array( $_GET['post_status'], array( '', 'all' ), true ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}
		$counts = (array) wp_count_posts( self::POST_TYPE );
		unset( $counts['trash'], $counts['auto-draft'], $counts['inherit'] );
		return 0 === array_sum( $counts );
	}

	/** 空一覧の箱を見出しの下へ配置する。 @return void */
	public function empty_list(): void {
		if ( ! $this->is_empty_list() ) {
			return;
		}
		?>
		<div class="vkbm-ticket-empty" hidden>
			<h2><?php esc_html_e( 'There are no ticket types yet.', 'vk-booking-manager' ); ?></h2>
			<p><?php esc_html_e( 'Register ticket types to give members, such as monthly courses or multi-use tickets.', 'vk-booking-manager' ); ?></p>
			<p><?php esc_html_e( 'You do not need to register ticket types if your business does not use tickets.', 'vk-booking-manager' ); ?></p>
			<a class="button button-primary button-hero" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . self::POST_TYPE ) ); ?>"><?php esc_html_e( 'Add ticket type', 'vk-booking-manager' ); ?></a>
		</div>
		<?php
	}

	/**
	 * 保存結果を種類の用語に揃える。
	 *
	 * @param array $messages 通知。
	 * @return array 通知。
	 */
	public function messages( array $messages ): array {
		$messages[ self::POST_TYPE ]    = array_fill( 0, 11, __( 'Ticket type saved.', 'vk-booking-manager' ) );
		$messages[ self::POST_TYPE ][0] = '';
		$messages[ self::POST_TYPE ][2] = __( 'Ticket type updated.', 'vk-booking-manager' );
		$messages[ self::POST_TYPE ][3] = __( 'Ticket type updated.', 'vk-booking-manager' );
		return $messages;
	}

	/**
	 * 一括操作結果を種類の用語に揃える。
	 *
	 * @param array $messages 通知。
	 * @param array $counts 操作件数。
	 * @return array 通知。
	 */
	public function bulk_messages( array $messages, array $counts ): array {
		$n                           = $counts[ self::POST_TYPE ] ?? array();
		$messages[ self::POST_TYPE ] = array(
			/* translators: %s: 種類の件数。 */
			'updated'   => _n( '%s ticket type updated.', '%s ticket types updated.', $n['updated'] ?? 0, 'vk-booking-manager' ),
			/* translators: %s: 種類の件数。 */
			'locked'    => _n( '%s ticket type not updated because someone is editing it.', '%s ticket types not updated because someone is editing them.', $n['locked'] ?? 0, 'vk-booking-manager' ),
			/* translators: %s: 種類の件数。 */
			'deleted'   => _n( '%s ticket type permanently deleted.', '%s ticket types permanently deleted.', $n['deleted'] ?? 0, 'vk-booking-manager' ),
			/* translators: %s: 種類の件数。 */
			'trashed'   => _n( '%s ticket type moved to Trash.', '%s ticket types moved to Trash.', $n['trashed'] ?? 0, 'vk-booking-manager' ),
			/* translators: %s: 種類の件数。 */
			'untrashed' => _n( '%s ticket type restored from Trash.', '%s ticket types restored from Trash.', $n['untrashed'] ?? 0, 'vk-booking-manager' ),
		);
		return $messages;
	}

	/** 管理画面用の資産を読み込む。 @return void */
	public function enqueue(): void {
		$screen = get_current_screen();
		if ( $screen && self::POST_TYPE === $screen->post_type ) {
			wp_enqueue_script( 'vkbm-ticket-types', plugins_url( 'assets/js/admin-ticket-types.js', VKBM_PLUGIN_FILE ), array(), VKBM_VERSION, true );
			wp_enqueue_style( 'vkbm-ticket-types', plugins_url( 'build/assets/css/vkbm-ticket-types.min.css', VKBM_PLUGIN_FILE ), array(), VKBM_VERSION );
		}
	}

	/**
	 * 一覧列を返す。
	 *
	 * @param array $columns 標準列。
	 * @return array 一覧列。
	 */
	public function columns( array $columns ): array {
		return array(
			'cb'       => $columns['cb'],
			'title'    => __( 'Name', 'vk-booking-manager' ),
			'uses'     => __( 'Uses', 'vk-booking-manager' ),
			'validity' => __( 'Validity', 'vk-booking-manager' ),
			'menus'    => $this->menu_label(),
		);
	}

	/**
	 * 店舗の呼び方を反映する。
	 *
	 * @return string 対象メニューの見出し。
	 */
	public function menu_label(): string {
		/* translators: %s: 店舗が設定したメニューの呼び方。 */
		return vkbm_get_admin_menu_label_text( __( 'Eligible service menus', 'vk-booking-manager' ), __( 'Eligible %s', 'vk-booking-manager' ) );
	}

	/**
	 * 一覧の条件を表示する。
	 *
	 * @param string $column 列名。
	 * @param int    $id 投稿ID。
	 * @return void
	 */
	public function column( string $column, int $id ): void {
		$r = get_post_meta( $id, self::META_KEY, true );
		if ( ! is_array( $r ) ) {
			return;
		}
		if ( 'uses' === $column ) {
			if ( null === $r['uses'] ) {
				echo esc_html__( 'Unlimited', 'vk-booking-manager' );
			} else {
				/* translators: %d: 利用回数。 */
				$format = 'monthly' === $r['grant_mode'] ? _n( 'Monthly %d use', 'Monthly %d uses', $r['uses'], 'vk-booking-manager' ) : _n( '%d use in total', '%d uses in total', $r['uses'], 'vk-booking-manager' );
				echo esc_html( sprintf( $format, $r['uses'] ) );
			}
		} elseif ( 'validity' === $column ) {
			if ( 'monthly' === $r['grant_mode'] ) {
				echo esc_html( null === $r['uses'] ? __( 'While contracted', 'vk-booking-manager' ) : __( 'First through last day of that month', 'vk-booking-manager' ) );
			} else {
				/* translators: %d: 付与日からの有効期間。 */
				$format = 'days' === $r['validity_unit'] ? _n( '%d day from the grant date', '%d days from the grant date', $r['validity_value'], 'vk-booking-manager' ) : _n( '%d month from the grant date', '%d months from the grant date', $r['validity_value'], 'vk-booking-manager' );
				echo esc_html( sprintf( $format, $r['validity_value'] ) );
			}
		} elseif ( 'menus' === $column ) {
			$available = array_filter( $r['menu_ids'], array( self::class, 'available_menu' ) );
			echo esc_html( implode( ', ', array_map( 'get_the_title', array_slice( $available, 0, 3 ) ) ) );
			if ( count( $available ) > 3 ) {
				/* translators: %d: 残りのメニュー数。 */
				echo esc_html( sprintf( __( ' and %d more', 'vk-booking-manager' ), count( $available ) - 3 ) );
			}
			if ( ! $available ) {
				/* translators: %s: 店舗が設定したメニューの呼び方。 */
				echo esc_html( vkbm_get_admin_menu_label_text( __( 'Please select service menus again.', 'vk-booking-manager' ), __( 'Please select %s again.', 'vk-booking-manager' ) ) );
			}
		}
	}

	/**
	 * クイック編集を除く。
	 *
	 * @param array    $actions 操作。
	 * @param \WP_Post $post 投稿。
	 * @return array 操作。
	 */
	public function row_actions( array $actions, \WP_Post $post ): array {
		if ( self::POST_TYPE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'] );
			static $counts = null;
			if ( null === $counts ) {
				$counts = Ticket_Grants::active_counts();
			}
			if ( ! empty( $counts[ $post->ID ] ) ) {
				unset( $actions['trash'], $actions['delete'] );
				$actions['in_use'] = '<a class="no-break" href="' . esc_url( get_edit_post_link( $post->ID ) ) . '">' . esc_html__( 'In use: cannot be deleted', 'vk-booking-manager' ) . '</a>';
			}
		}
		return $actions;
	}

	/**
	 * 一括編集を除く。
	 *
	 * @param array $actions 操作。
	 * @return array 操作。
	 */
	public function bulk_actions( array $actions ): array {
		unset( $actions['edit'] );
		return $actions;
	}
}
