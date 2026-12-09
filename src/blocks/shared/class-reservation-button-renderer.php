<?php
/**
 * 予約ボタンの共通描画ヘルパー。
 *
 * メニューループブロックの予約ボタンと、予約に進むボタンブロックで
 * 同じリンク生成・無効ボタン描画ロジックを共有するためのクラス。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use VKBookingManager\Common\Reservation_Page_Url;
use VKBookingManager\Availability\Menu_Date_Filter;
use VKBookingManager\Common\Service_Period;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_Post;
use function add_query_arg;
use function esc_attr;
use function esc_html;
use function esc_url;
use function vkbm_get_menu_label_text;

/**
 * 予約ボタンの共通描画ヘルパー。
 */
class Reservation_Button_Renderer {

	/**
	 * オンライン予約不可を表すメタキー。
	 */
	public const META_ONLINE_UNAVAILABLE = '_vkbm_online_unavailable';

	/**
	 * 予約ボタンの既定ラベルを参照する基本設定のキー。
	 */
	public const SETTING_RESERVE_LABEL = 'menu_loop_reserve_button_label';

	/**
	 * ボタンサイズ: 極小サイズ（vkbm-button__xs）。
	 */
	public const SIZE_XS = 'xs';

	/**
	 * ボタンサイズ: 小さいサイズ（vkbm-button__sm）。
	 */
	public const SIZE_SM = 'sm';

	/**
	 * ボタンサイズ: 大きいサイズ（vkbm-button__lg）。
	 */
	public const SIZE_LG = 'lg';

	/**
	 * ボタンサイズ指定値とサイズ修飾クラスの対応表。
	 * 標準サイズは指定なし（サイズクラス無し）で表すため、ここには含めない。
	 */
	private const SIZE_CLASS_MAP = array(
		self::SIZE_XS => 'vkbm-button__xs',
		self::SIZE_SM => 'vkbm-button__sm',
		self::SIZE_LG => 'vkbm-button__lg',
	);

	/**
	 * 基本設定リポジトリ。
	 *
	 * @var Settings_Repository
	 */
	private $settings_repository;

	/**
	 * 基本設定のキャッシュ。
	 *
	 * @var array<string,mixed>|null
	 */
	private $provider_settings = null;

	/**
	 * コンストラクタ。
	 *
	 * @param Settings_Repository|null $settings_repository 基本設定リポジトリ。
	 */
	public function __construct( ?Settings_Repository $settings_repository = null ) {
		$this->settings_repository = $settings_repository ?? new Settings_Repository();
	}

	/**
	 * 予約ページのURL（クエリなし）を取得する。
	 *
	 * @return string 設定済みで使えるなら予約ページのURL、未設定・使えないなら空文字。
	 */
	public function get_reservation_page_url(): string {
		return Reservation_Page_Url::get_url( $this->get_provider_settings() );
	}

	/**
	 * 指定プランの予約ページリンク（menu_id 付き）を組み立てる。
	 *
	 * 表示中の URL に有効な date / check_out_date があれば、リンクにも付けて予約画面へ引き継ぐ。
	 *
	 * @param WP_Post $post サービスメニュー投稿。
	 * @return string 予約ページURL。予約ページ未設定時は空文字。
	 */
	public function build_reservation_link( WP_Post $post ): string {
		$reservation_url = $this->get_reservation_page_url();

		if ( '' === $reservation_url ) {
			return '';
		}

		// 表示中の URL に選択済みの日付があれば、検証したうえで予約画面へ引き継ぐ。
		return add_query_arg(
			array_merge(
				array(
					'menu_id' => (string) $post->ID,
				),
				Menu_Date_Filter::carry_dates_from_request()
			),
			$reservation_url
		);
	}

	/**
	 * 予約ボタンの既定ラベルを取得する。
	 *
	 * 基本設定にラベルが設定されていればそれを、無ければ標準ラベルを返す。
	 *
	 * @return string ボタンラベル。
	 */
	public function get_default_reserve_label(): string {
		$settings = $this->get_provider_settings();
		$label    = trim( (string) ( $settings[ self::SETTING_RESERVE_LABEL ] ?? '' ) );

		if ( '' === $label ) {
			$label = __( 'Proceed to Reservation', 'vk-booking-manager' );
		}

		return $label;
	}

	/**
	 * 指定プランがオンライン予約不可かどうかを返す。
	 *
	 * @param WP_Post $post サービスメニュー投稿。
	 * @return bool オンライン予約不可なら true。
	 */
	public function is_online_unavailable( WP_Post $post ): bool {
		return '1' === (string) get_post_meta( $post->ID, self::META_ONLINE_UNAVAILABLE, true );
	}

	/**
	 * 予約ボタン1つ分のHTMLを生成する。
	 *
	 * オンライン予約不可の場合は無効状態の span を、可能な場合はリンクを返す。
	 * 予約ページが未設定でリンク先が決められない場合は空文字を返す。
	 * オンライン予約不可の場合、可視ラベルは $args['label'] や基本設定の値に
	 * かかわらず「ウェブ予約不可」（Online reservation unavailable）に固定される。
	 *
	 * @param WP_Post              $post  サービスメニュー投稿。
	 * @param array<string,string> $args {
	 *     描画オプション。
	 *
	 *     @type string $label             ボタンラベル。空なら既定ラベルを使う（オンライン予約不可の場合は無視される）。
	 *     @type string $extra_classes     追加するクラス名（スペース区切り）。
	 *     @type string $size              ボタンサイズ。'xs' / 'sm' / 'lg' のいずれか。省略時および想定外の値は標準サイズ（サイズクラス無し）。
	 *     @type string $fallback_url      予約ページ未設定時に使う代替URL。
	 *     @type string $accessible_suffix アクセシブルネームに追記するプラン名等。
	 * }
	 * @return string ボタンHTML。生成できない場合は空文字。
	 */
	public function render_button( WP_Post $post, array $args = array() ): string {
		// 終了案内も予約ボタンと同じサイズにする。任意のクラスは受け付けない。
		$size       = (string) ( $args['size'] ?? '' );
		$size_class = self::SIZE_CLASS_MAP[ $size ] ?? '';

		$period = Service_Period::get_period( $post->ID );
		if ( '1' === (string) get_post_meta( $post->ID, '_vkbm_keep_ended_in_list', true )
			&& Service_Period::is_ended( $period['end'], Service_Period::get_today() ) ) {
			$settings    = $this->get_provider_settings();
			$ended_label = trim( (string) ( $settings['menu_loop_ended_label'] ?? '' ) );
			if ( '' === $ended_label ) {
				$ended_label = __( 'Reservations have ended', 'vk-booking-manager' );
			}
			$title      = trim( (string) ( $args['accessible_suffix'] ?? get_the_title( $post ) ) );
			$class_attr = '' !== $size_class ? 'vkbm-reservation-ended ' . $size_class : 'vkbm-reservation-ended';
			return sprintf(
				'<span class="%3$s"><span aria-hidden="true">%1$s</span><span class="screen-reader-text">%1$s：%2$s</span></span>',
				esc_html( $ended_label ),
				esc_html( $title ),
				esc_attr( $class_attr )
			);
		}

		$label = trim( (string) ( $args['label'] ?? '' ) );
		if ( '' === $label ) {
			$label = $this->get_default_reserve_label();
		}

		$extra_classes = trim( (string) ( $args['extra_classes'] ?? '' ) );

		// 終了案内と同じ固定のサイズ対応表を使う。
		$base_classes = '' !== $size_class ? 'vkbm-button ' . $size_class : 'vkbm-button';
		$class_attr   = '' !== $extra_classes ? $base_classes . ' ' . $extra_classes : $base_classes;

		// アクセシブルネーム（読み上げ用ラベル）にプラン名等を含める。
		$accessible_suffix = trim( (string) ( $args['accessible_suffix'] ?? '' ) );
		$aria_label        = '' !== $accessible_suffix
			? sprintf( '%1$s: %2$s', $label, $accessible_suffix )
			: '';

		// 先に予約リンク（menu_id 付き）を解決する。未設定時は代替URLにフォールバック。
		// リンク先が決められない場合は、オンライン予約可否にかかわらずボタンを出さない
		// （予約ページ未設定時はボタンを隠すという要件・docblock に合わせる）。
		$reserve_url = $this->build_reservation_link( $post );
		if ( '' === $reserve_url ) {
			$reserve_url = trim( (string) ( $args['fallback_url'] ?? '' ) );
		}

		if ( '' === $reserve_url ) {
			return '';
		}

		// オンライン予約が無効の場合はグレーアウトした非活性ボタンを表示する。
		if ( $this->is_online_unavailable( $post ) ) {
			// 可視ラベルを「ウェブ予約不可」に固定する。ブロック属性や基本設定で
			// 独自ラベルが指定されていても、予約不可のメニューではボタンが押せない
			// 理由がラベル自体から伝わるよう、こちらを優先する（issue #451）。
			$disabled_label = __( 'Online reservation unavailable', 'vk-booking-manager' );

			// 無効理由（ホバー時の補助として title に残す）。
			$disabled_reason = vkbm_get_menu_label_text(
				__( 'This menu does not accept online reservations.', 'vk-booking-manager' ),
				/* translators: %s: menu term set in the settings (e.g. Plan). */
				__( 'This %s does not accept online reservations.', 'vk-booking-manager' )
			);

			// 読み上げ用の隠しテキスト（screen-reader-text）にはプラン名のみを含める。
			// 可視ラベル自体が「ウェブ予約不可」＝無効理由を表すようになったため、
			// 同じ意味の理由文をここでも重ねて読み上げると冗長になるため含めない。
			// ただしプラン名（accessible_suffix）は、どのプランのボタンかを伝えるために残す。
			$hidden_text = '' !== trim( $accessible_suffix )
				? sprintf( '<span class="screen-reader-text"> %s</span>', esc_html( $accessible_suffix ) )
				: '';

			// role="link" は「たどれるリンク」を意味し aria-disabled と衝突するため付けない。
			// 非活性であることは aria-disabled="true" のみで表現する。
			return sprintf(
				'<span class="%1$s is-disabled" aria-disabled="true" title="%2$s">%3$s%4$s</span>',
				esc_attr( $class_attr ),
				esc_attr( $disabled_reason ),
				esc_html( $disabled_label ),
				$hidden_text
			);
		}

		$aria_label_attr = '' !== $aria_label ? sprintf( ' aria-label="%s"', esc_attr( $aria_label ) ) : '';

		return sprintf(
			'<a class="%1$s" href="%2$s"%4$s>%3$s</a>',
			esc_attr( $class_attr ),
			esc_url( $reserve_url ),
			esc_html( $label ),
			$aria_label_attr
		);
	}

	/**
	 * 基本設定をリポジトリから取得する（リクエスト単位でキャッシュ）。
	 *
	 * @return array<string,mixed>
	 */
	private function get_provider_settings(): array {
		if ( null === $this->provider_settings ) {
			$settings                = $this->settings_repository->get_settings();
			$this->provider_settings = is_array( $settings ) ? $settings : array();
		}

		return $this->provider_settings;
	}
}
