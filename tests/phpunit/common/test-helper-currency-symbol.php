<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\Common;

use VKBookingManager\Common\VKBM_Helper;
use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;
use ReflectionMethod;

/**
 * @group common
 */
class Helper_Currency_Symbol_Test extends WP_UnitTestCase {
	/**
	 * 未保存・空文字・ネットワーク設定の優先順を確認します。
	 *
	 * @return void
	 */
	public function test_resolve_site_locale(): void {
		$method = new ReflectionMethod( VKBM_Helper::class, 'resolve_site_locale' );
		$cases  = array(
			'定数だけが設定済み'                 => array( 'ja_JP', false, false, false, 'ja_JP' ),
			'サイト設定は定数より優先'           => array( 'ja_JP', 'en_US', false, false, 'en_US' ),
			'保存済みの空文字は定数より優先'     => array( 'ja_JP', '', false, false, '' ),
			'ネットワーク設定'                   => array( false, false, 'ja_JP', true, 'ja_JP' ),
			'ネットワーク未保存なら定数を使用'   => array( 'ja_JP', false, false, true, 'ja_JP' ),
			'単一サイトはネットワークを参照しない' => array( false, false, 'ja_JP', false, '' ),
		);

		foreach ( $cases as $name => $case ) {
			$this->assertSame( $case[4], $method->invoke( null, $case[0], $case[1], $case[2], $case[3] ), $name );
		}
	}

	/**
	 * サイトの言語から通貨記号の既定値を取得できることを確認します。
	 *
	 * @return void
	 */
	public function test_get_default_currency_symbol(): void {
		$original_language = get_option( 'WPLANG', false );
		$test_cases        = array(
			array(
				'name'     => '日本語サイトで英語の表示ロケール',
				'language' => 'ja_JP',
				'locale'   => 'en_US',
				'expected' => '¥',
			),
			array(
				'name'     => '英語サイトで英語の表示ロケール',
				'language' => 'en_US',
				'locale'   => 'en_US',
				'expected' => '$',
			),
			array(
				'name'     => '英語サイトで日本語の表示ロケール',
				'language' => 'en_US',
				'locale'   => 'ja_JP',
				'expected' => '$',
			),
			array(
				'name'     => 'サイト言語が空の境界値',
				'language' => '',
				'locale'   => 'en_US',
				'expected' => '$',
			),
		);

		try {
			foreach ( $test_cases as $case ) {
				// 表示ロケールとは独立にサイトの言語を設定する。
				delete_option( 'WPLANG' );
				update_option( 'WPLANG', $case['language'] );
				$switched = switch_to_locale( $case['locale'] );
				try {
					$this->assertSame( $case['expected'], VKBM_Helper::get_default_currency_symbol(), $case['name'] );
				} finally {
					if ( $switched ) {
						restore_previous_locale();
					}
				}
			}
		} finally {
			if ( false === $original_language ) {
				delete_option( 'WPLANG' );
			} else {
				update_option( 'WPLANG', $original_language );
			}
		}
	}

	public function test_get_currency_symbol(): void {
		$original_settings = get_option( Settings_Repository::OPTION_KEY, false );
		$original_language = get_option( 'WPLANG', false );
		$test_cases = [
			[
				'name'       => 'uses_setting_symbol',
				'conditions' => [
					'options' => [
						'currency_symbol' => '€',
					],
					'locale'   => 'en_US',
					'language' => 'ja_JP',
				],
				'expected'   => '€',
			],
			[
				'name'       => 'uses_japanese_site_language_during_english_locale',
				'conditions' => [
					'options' => [
						'currency_symbol' => '',
					],
					'locale'   => 'en_US',
					'language' => 'ja_JP',
				],
				'expected'   => '¥',
			],
			[
				'name'       => 'uses_default_dollar_when_empty',
				'conditions' => [
					'options' => [
						'currency_symbol' => '',
					],
					'locale'   => 'en_US',
					'language' => '',
				],
				'expected'   => '$',
			],
			[
				'name'       => 'trims_setting_symbol',
				'conditions' => [
					'options' => [
						'currency_symbol' => '  ¥ ',
					],
					'locale'   => 'en_US',
					'language' => '',
				],
				'expected'   => '¥',
			],
		];

		try {
			foreach ( $test_cases as $case ) {
				delete_option( Settings_Repository::OPTION_KEY );
				update_option( 'WPLANG', $case['conditions']['language'] );

				$options = $case['conditions']['options'] ?? [];
				if ( $options ) {
					update_option( Settings_Repository::OPTION_KEY, $options );
				}

				$locale   = $case['conditions']['locale'] ?? '';
				$switched = false;
				if ( is_string( $locale ) && '' !== $locale ) {
					$switched = switch_to_locale( $locale );
				}

				try {
					$actual = VKBM_Helper::get_currency_symbol();
					$this->assertSame( $case['expected'], $actual, $case['name'] );
				} finally {
					if ( $switched ) {
						restore_previous_locale();
					}
				}
			}
		} finally {
			if ( false === $original_settings ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original_settings );
			}
			if ( false === $original_language ) {
				delete_option( 'WPLANG' );
			} else {
				update_option( 'WPLANG', $original_language );
			}
		}
	}
}
