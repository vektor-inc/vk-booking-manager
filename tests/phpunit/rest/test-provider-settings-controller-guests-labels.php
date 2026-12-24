<?php
/**
 * PR #274 / #263: 数量ラベルの公開 REST と PHP 整形の契約。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\Tests\REST;

use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_REST_Request;
use WP_UnitTestCase;

/** 数量ラベルを消費する公開 API と通知用ヘルパーを照合する。 */
class Provider_Settings_Controller_Guests_Labels_Test extends WP_UnitTestCase {
	/**
	 * PR #274 の元 E2E と同じ設定変更の順序を返す。
	 *
	 * @return array 条件別の設定・期待値。
	 */
	public function guests_labels_provider(): array {
		return array(
			'未設定は日本語の既定値'  => array( array( array( null, null, '名', '人数', '5名' ) ) ),
			'空単位は数値のみ'     => array( array( array( '', null, '', '人数', '5' ) ) ),
			'全角単位は詰める'     => array( array( array( '台', null, '台', '人数', '5台' ) ) ),
			'英字単位は空白を挟む'   => array( array( array( 'seats', null, 'seats', '人数', '5 seats' ) ) ),
			'空単位から名に戻す'    => array( array( array( '', null, '', '人数', '5' ), array( '名', null, '名', '人数', '5名' ) ) ),
			'空見出しは人数'      => array( array( array( null, '', '名', '人数', '5名' ) ) ),
			'指定見出しは台数'     => array( array( array( null, '台数', '名', '台数', '5名' ) ) ),
			'未設定と空文字を区別する' => array( array( array( null, null, '名', '人数', '5名', true ), array( '', null, '', '人数', '5' ) ) ),
		);
	}

	/**
	 * PR #274: REST の実効値と PHP の数量表記を確認する。
	 *
	 * @dataProvider guests_labels_provider
	 * @param array $steps 設定更新と検証の順序。
	 */
	public function test_get_settings( array $steps ): void {
		global $l10n;
		$original_translation = $l10n['vk-booking-manager'] ?? null;
		$original             = get_option( Settings_Repository::OPTION_KEY, false );
		$switched             = switch_to_locale( 'ja' );
		try {
			// 翻訳も実物を使い、英語を否定して通る検証を避ける。
			// 翻訳コントローラーにファイルを残さず、元の翻訳オブジェクトを後で戻す。
			$translation = new \MO();
			$this->assertTrue( $translation->import_from_file( dirname( __DIR__, 3 ) . '/languages/vk-booking-manager-ja.mo' ) );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 翻訳ファイルをコントローラーへ残さず、このテストだけ日本語にする。
			$l10n['vk-booking-manager'] = $translation;
			foreach ( $steps as $step ) {
				$settings = ( new Settings_Repository() )->get_default_settings();
				unset( $settings['guests_unit_label'], $settings['guests_count_label'] );
				// 未設定キーと明示的な null の保存を別々に通す（PR #274）。
				foreach ( array(
					'guests_unit_label'  => $step[0],
					'guests_count_label' => $step[1],
				) as $key => $value ) {
					if ( null !== $value || ( 'guests_unit_label' === $key && ! empty( $step[5] ) ) ) {
						$settings[ $key ] = $value;
					}
				}
				// 保存時のサニタイズでも null と空文字を区別する。
				$settings = ( new \VKBookingManager\ProviderSettings\Settings_Sanitizer() )->sanitize(
					$settings,
					( new Settings_Repository() )->get_default_settings()
				);
				$this->assertSame( $step[0], $settings['guests_unit_label'] );
				update_option( Settings_Repository::OPTION_KEY, $settings );

				// 元の E2E と同じ公開 REST ルートを通す。
				$response = rest_do_request( new WP_REST_Request( 'GET', '/vkbm/v1/provider-settings' ) );
				$this->assertSame( 200, $response->get_status() );
				$data = $response->get_data();
				$this->assertSame( $step[2], $data['guests_unit_label'] );
				$this->assertSame( $step[3], $data['guests_count_label'] );
				$this->assertSame( $step[3], vkbm_get_guests_count_label() );
				$this->assertSame( $step[4], vkbm_format_guests_count( 5 ) );
			}
		} finally {
			// 元のオプションとロケールへ戻す。
			if ( false === $original ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original );
			}
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( null === $original_translation ) {
				unset( $l10n['vk-booking-manager'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 退避した翻訳状態を復元する。
				$l10n['vk-booking-manager'] = $original_translation;
			}
		}
	}
}
