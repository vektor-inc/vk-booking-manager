<?php
/**
 * BM設定の規約類を任意のページに表示する。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Blocks;

use VKBookingManager\Capabilities\Capabilities;
use VKBookingManager\Common\Privacy_Policy_Url;
use VKBookingManager\ProviderSettings\Settings_Repository;
use VKBookingManager\REST\Provider_Settings_Controller;
use VKBookingManager\Multilingual\Multilingual_Labels;

/** 規約・ポリシーリンクの登録と描画。 */
class Policy_Links_Block {
	/**
	 * 設定の読み出し元。
	 *
	 * @var Settings_Repository
	 */
	private Settings_Repository $settings_repository;

	/**
	 * 設定の読み出し元を受け取る。
	 *
	 * @param Settings_Repository $settings_repository 設定の読み出し元。
	 */
	public function __construct( Settings_Repository $settings_repository ) {
		$this->settings_repository = $settings_repository;
	}

	/**
	 * 登録フックを追加する。
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * メタデータからブロックと翻訳を登録する。
	 *
	 * @return void
	 */
	public function register_block(): void {
		if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'vk-booking-manager/policy-links' ) ) {
			return;
		}
		register_block_type_from_metadata(
			VKBM_PLUGIN_DIR_PATH . 'build/blocks/policy-links',
			array( 'render_callback' => array( $this, 'render_block' ) )
		);
		wp_set_script_translations( 'vk-booking-manager-policy-links-editor-script', 'vk-booking-manager', VKBM_PLUGIN_DIR_PATH . 'languages' );
	}

	/**
	 * 公開済み設定からリンクと本文を描画する。
	 *
	 * @param array $attributes 表示する項目。
	 * @return string ブロックのHTML。
	 */
	public function render_block( array $attributes ): string {
		$settings = $this->settings_repository->get_settings();
		$footer   = Provider_Settings_Controller::build_footer_data( $settings );
		// 予約画面と同じロケールの本文を読み、プライバシーの公開方法は共通処理に任せる。
		$cancellation     = isset( $settings['provider_cancellation_policy'] ) && is_scalar( $settings['provider_cancellation_policy'] )
			? Multilingual_Labels::resolve_text( 'provider_cancellation_policy', (string) $settings['provider_cancellation_policy'] ) : '';
		$policies         = array(
			'showCancellationPolicy' => array(
				'label'   => __( 'Cancellation policy', 'vk-booking-manager' ),
				'url'     => '',
				'content' => $cancellation,
			),
			'showTermsOfService'     => array(
				'label'   => __( 'System Terms of Use', 'vk-booking-manager' ),
				'url'     => '',
				'content' => isset( $settings['provider_terms_of_service'] ) && is_scalar( $settings['provider_terms_of_service'] ) ? (string) $settings['provider_terms_of_service'] : '',
			),
			'showPrivacyPolicy'      => array_merge(
				$footer['privacy_policy'],
				array( 'label' => __( 'Privacy policy', 'vk-booking-manager' ) )
			),
		);
		$links            = '';
		$dialogs          = '';
		$missing          = array();
		$privacy_disabled = false;
		$privacy_problem  = null;
		foreach ( $policies as $key => $policy ) {
			if ( isset( $attributes[ $key ] ) && ! $attributes[ $key ] ) {
				continue;
			}
			$url = preg_match( '/^https?:\/\//i', $policy['url'] ) ? esc_url( $policy['url'], array( 'http', 'https' ) ) : '';
			if ( '' === $url && '' === trim( (string) $policy['content'] ) ) {
				if ( 'showPrivacyPolicy' === $key ) {
					$mode             = Privacy_Policy_Url::get_mode( $settings );
					$privacy_disabled = Privacy_Policy_Url::MODE_NONE === $mode;
					$privacy_problem  = Privacy_Policy_Url::MODE_URL === $mode ? Privacy_Policy_Url::get_problem( $settings ) : null;
				}
				if ( ! $privacy_disabled && null === $privacy_problem ) {
					$missing[] = $policy['label'];
				}
				continue;
			}
			$id     = '' === $url ? wp_unique_id( 'vkbm-policy-' ) : '';
			$links .= '<li class="vkbm-policy-links__item">' . $this->render_link( $policy['label'], $url, $id ) . '</li>';
			if ( '' === $url ) {
				$dialogs .= $this->render_dialog( $policy['label'], $policy['content'], $id );
			}
		}
		// 編集画面には、リンクが一部だけ欠ける場合も理由を添える。
		$notice = '';
		if ( $this->is_rest_request() && current_user_can( 'edit_posts' ) ) {
			if ( '' === $links || ! empty( $missing ) || $privacy_disabled || null !== $privacy_problem ) {
				$notice = $this->render_empty_notice( $missing, $privacy_disabled, $privacy_problem );
			}
		}
		if ( '' === $links ) {
			return $notice;
		}
		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'vkbm-policy-links' ) ) . '>'
			. '<ul class="vkbm-policy-links__list">' . $links . '</ul>'
			. $dialogs . $notice . '</div>';
	}

	/**
	 * 現在のリクエストが REST API 経由（エディターのプレビュー描画）かどうか。
	 *
	 * `REST_REQUEST` 定数は一度定義すると同じプロセスの他テストにも残るため、
	 * テストはサブクラスでこのメソッドだけを差し替える。
	 *
	 * @return bool REST API 経由なら true。
	 */
	protected function is_rest_request(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * URLまたは本文を開くリンクを描画する。
	 *
	 * @param string $label 項目名。
	 * @param string $url リンク先URL。
	 * @param string $id 本文ダイアログのID。
	 * @return string リンクHTML。
	 */
	private function render_link( string $label, string $url, string $id ): string {
		if ( '' !== $url ) {
			// 予約フッターと同じ読み上げ名で、別タブに開くことを伝える。
			/* translators: %s: link text (e.g. Privacy policy) */
			$accessible_label = sprintf( __( '%s (opens in a new tab)', 'vk-booking-manager' ), $label );
			return '<a class="vkbm-policy-links__link" href="' . esc_url( $url, array( 'http', 'https' ) ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $accessible_label ) . '"><span class="vkbm-policy-links__link-text">' . esc_html( $label ) . '</span></a>';
		}
		return '<button type="button" class="vkbm-policy-links__link"'
			. ' aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '"'
			. ' data-vkbm-policy-open="' . esc_attr( $id ) . '"><span class="vkbm-policy-links__link-text">' . esc_html( $label ) . '</span></button>';
	}

	/**
	 * エディターの案内から別タブで開くリンクを描画する。
	 *
	 * @param string $label リンクの表示名。
	 * @param string $url   リンク先URL。
	 * @return string リンクHTML。
	 */
	private function render_notice_link( string $label, string $url ): string {
		/* translators: %s: link text (e.g. Privacy policy) */
		$accessible_label = sprintf( __( '%s (opens in a new tab)', 'vk-booking-manager' ), $label );
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $accessible_label ) . '">'
			. esc_html( $label ) . '</a>';
	}

	/**
	 * 本文のダイアログを描画する。
	 *
	 * @param string $label 項目名。
	 * @param string $content 本文。
	 * @param string $id ダイアログのID。
	 * @return string ダイアログHTML。
	 */
	private function render_dialog( string $label, string $content, string $id ): string {
		return '<dialog class="vkbm-policy-links__dialog" id="' . esc_attr( $id ) . '"'
			. ' aria-labelledby="' . esc_attr( $id . '-title' ) . '">'
			. '<div class="vkbm-policy-links__panel"><header class="vkbm-policy-links__header">'
			. '<h2 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $label ) . '</h2>'
			. '<button type="button" class="vkbm-policy-links__close" data-vkbm-policy-close>'
			. esc_html__( 'Close', 'vk-booking-manager' ) . '</button></header>'
			. '<div class="vkbm-policy-links__body" role="region" tabindex="0"'
			. ' aria-labelledby="' . esc_attr( $id . '-title' ) . '">' . esc_html( $content ) . '</div></div></dialog>';
	}

	/**
	 * エディタで空状態からの操作を案内する。
	 *
	 * @param array      $missing          オンになっている未入力の項目名。
	 * @param bool       $privacy_disabled プライバシーの指定方法が未選択か。
	 * @param array|null $privacy_problem  使えない固定ページの情報。
	 * @return string 案内HTML。
	 */
	private function render_empty_notice( array $missing, bool $privacy_disabled, ?array $privacy_problem ): string {
		$messages = array();
		if ( empty( $missing ) && ! $privacy_disabled && null === $privacy_problem ) {
			$messages[] = '<p>' . esc_html__( 'Enable the policies you want to display.', 'vk-booking-manager' ) . '</p>';
		}
		if ( ! empty( $missing ) ) {
			$message = '<p>' . esc_html__( 'Empty policies:', 'vk-booking-manager' ) . ' ' . esc_html( implode( ', ', $missing ) ) . '</p>';
			// 設定画面を開ける利用者にだけ導線を表示する。
			if ( current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
				$message .= '<p>' . esc_html__( 'Set policy text or URLs in BM Settings.', 'vk-booking-manager' ) . '</p>'
					. '<p>' . $this->render_notice_link( __( 'Configure terms and policies in BM Settings', 'vk-booking-manager' ), admin_url( 'admin.php?page=vkbm-provider-settings&tab=consent' ) ) . '</p>';
			} else {
				$message .= '<p>' . esc_html__( 'Ask the site administrator to configure policy text or URLs.', 'vk-booking-manager' ) . '</p>';
			}
			$messages[] = $message;
		}
		if ( $privacy_disabled ) {
			$message = '<p>' . esc_html__( 'No privacy policy method has been selected in BM Settings (still set to "please select").', 'vk-booking-manager' ) . '</p>';
			if ( current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
				$message .= '<p>' . $this->render_notice_link( __( 'Configure terms and policies in BM Settings', 'vk-booking-manager' ), admin_url( 'admin.php?page=vkbm-provider-settings&tab=consent' ) ) . '</p>';
			} else {
				$message .= '<p>' . esc_html__( 'Ask the site administrator to select a privacy policy method in BM Settings.', 'vk-booking-manager' ) . '</p>';
			}
			$messages[] = $message;
		}
		if ( null !== $privacy_problem ) {
			// 設定権限がない編集者には固定ページ名と操作できないリンクを見せない。
			if ( current_user_can( Capabilities::MANAGE_PROVIDER_SETTINGS ) ) {
				$action     = Privacy_Policy_Url::get_problem_action( $privacy_problem );
				$messages[] = '<p>' . Privacy_Policy_Url::build_problem_message( $privacy_problem ) . '</p>'
					. '<p>' . $this->render_notice_link( $action['label'], $action['url'] ) . '</p>';
			} else {
				$messages[] = '<p>' . esc_html__( 'Ask the site administrator to select the privacy policy page again in BM Settings.', 'vk-booking-manager' ) . '</p>';
			}
		}
		$items = array();
		foreach ( $messages as $message ) {
			$items[] = '<div class="vkbm-policy-links__notice-item">' . $message . '</div>';
		}
		return '<div class="vkbm-alert vkbm-alert__info vkbm-policy-links__notice" role="status">' . implode( '', $items ) . '</div>';
	}
}
