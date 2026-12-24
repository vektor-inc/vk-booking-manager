<?php

declare( strict_types=1 );

namespace VKBookingManager\Tests\ProviderSettings;

use VKBookingManager\ProviderSettings\Settings_Repository;
use WP_UnitTestCase;

/**
 * @group provider-settings
 */
class Settings_Repository_Test extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();

		delete_option( Settings_Repository::OPTION_KEY );
	}

	public function tear_down(): void {
		delete_option( Settings_Repository::OPTION_KEY );

		parent::tear_down();
	}

	/** PR #141: 指名設定の切り替え後の保存値と取得値を検証する。 */
	public function test_get_settings_staff_enabled(): void {
		$original = get_option( Settings_Repository::OPTION_KEY, false );
		try {
			$cases = array( '指名無効を保存' => false, '指名有効を保存' => true, '再度無効を保存' => false );
			foreach ( $cases as $condition => $expected ) {
				// WP-CLI と同じ WordPress option を更新して読み戻す。
				update_option( Settings_Repository::OPTION_KEY, array( 'staff_enabled' => $expected ) );
				$stored   = get_option( Settings_Repository::OPTION_KEY );
				$settings = ( new Settings_Repository() )->get_settings();
				$this->assertSame( $expected, $stored['staff_enabled'], $condition );
				$this->assertSame( $expected, $settings['staff_enabled'], $condition );
			}
		} finally {
			if ( false === $original ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $original );
			}
		}
	}

	public function test_get_settings(): void {
		$repository       = new Settings_Repository();
		$default_settings = $repository->get_default_settings();
		$stored_policy    = "保存済みキャンセルポリシー\n当日キャンセルはご連絡ください。";
		$stored_terms     = "保存済み利用規約\n本サービスの利用には同意が必要です。";
		$stored_payment   = '保存済みのお支払い案内';
		$stored_privacy   = '保存済みプライバシーポリシー';
		$default_policy   = $default_settings['provider_cancellation_policy'];
		$default_terms    = $default_settings['provider_terms_of_service'];
		$default_payment  = $default_settings['provider_payment_method'];
		$default_privacy  = $default_settings['provider_privacy_policy_content'];

		$test_cases = [
			[
				'test_condition_name' => 'vkbm_provider_settings が存在しない場合はデフォルト値を返す',
				'conditions'          => [
					'stored_settings' => null,
				],
				'expected'            => [
					'provider_cancellation_policy'    => $default_policy,
					'provider_terms_of_service'       => $default_terms,
					'provider_payment_method'         => $default_payment,
					'provider_privacy_policy_content' => $default_privacy,
				],
			],
			[
				'test_condition_name' => 'vkbm_provider_settings に保存値がある場合は保存値を返す',
				'conditions'          => [
					'stored_settings' => [
						'provider_cancellation_policy'    => $stored_policy,
						'provider_terms_of_service'       => $stored_terms,
						'provider_payment_method'         => $stored_payment,
						'provider_privacy_policy_content' => $stored_privacy,
					],
				],
				'expected'            => [
					'provider_cancellation_policy'    => $stored_policy,
					'provider_terms_of_service'       => $stored_terms,
					'provider_payment_method'         => $stored_payment,
					'provider_privacy_policy_content' => $stored_privacy,
				],
			],
		];

		foreach ( $test_cases as $case ) {
			if ( null === $case['conditions']['stored_settings'] ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $case['conditions']['stored_settings'] );
			}

			$settings = $repository->get_settings();

			$this->assertSame(
				$case['expected']['provider_cancellation_policy'],
				$settings['provider_cancellation_policy'],
				$case['test_condition_name']
			);
			$this->assertSame(
				$case['expected']['provider_terms_of_service'],
				$settings['provider_terms_of_service'],
				$case['test_condition_name']
			);
			$this->assertSame( $case['expected']['provider_payment_method'], $settings['provider_payment_method'], $case['test_condition_name'] );
			$this->assertSame( $case['expected']['provider_privacy_policy_content'], $settings['provider_privacy_policy_content'], $case['test_condition_name'] );
		}
	}

	/**
	 * お支払いの案内（provider_payment_method）の初期値が、サイトの言語ごとに
	 * カード決済と併用しても矛盾しない文章になっていることを検証する（#540）。
	 */
	public function test_get_default_settings(): void {
		$test_cases = [
			[
				'test_condition_name' => '日本語サイトの場合 => 日本語の初期値',
				'locale'              => 'ja',
				'expected'            => '現地でのお支払いには、現金・クレジットカード・交通系ICカードがご利用いただけます。',
			],
			[
				'test_condition_name' => '英語サイトの場合 => 英語の初期値',
				'locale'              => 'en_US',
				'expected'            => 'For on-site payment, we accept cash, credit cards, and transit IC cards.',
			],
		];

		foreach ( $test_cases as $case ) {
			// サイトの言語を locale フィルターで差し替えてから初期値を取得する。
			// （テスト環境に言語パックが無くても判定できるよう、switch_to_locale() は使わない）
			$locale        = $case['locale'];
			$locale_filter = static function () use ( $locale ): string {
				return $locale;
			};
			add_filter( 'locale', $locale_filter );

			$default_settings = ( new Settings_Repository() )->get_default_settings();

			// 次のケースへ影響を残さないよう、フィルターを取り除く。
			remove_filter( 'locale', $locale_filter );

			$this->assertSame(
				$case['expected'],
				$default_settings['provider_payment_method'],
				$case['test_condition_name']
			);
		}
	}

	/**
	 * 4つの初期文面が日本語・英語とも業種に依存した語を含まないことを確かめる。
	 */
	public function test_default_texts_use_neutral_wording_in_both_locales(): void {
		$keys = array(
			'provider_cancellation_policy',
			'provider_payment_method',
			'provider_terms_of_service',
			'provider_privacy_policy_content',
		);

		foreach ( array( 'ja', 'en_US' ) as $locale ) {
			// 言語ごとの初期値を取得する。
			$locale_filter = static function () use ( $locale ): string {
				return $locale;
			};
			add_filter( 'locale', $locale_filter );
			$defaults = ( new Settings_Repository() )->get_default_settings();
			remove_filter( 'locale', $locale_filter );

			// 4項目の文面から店舗・施術を前提とした語を排除する。
			foreach ( $keys as $key ) {
				$this->assertDoesNotMatchRegularExpression( '/施術|ご来店|当店|store|treatment|Company/i', $defaults[ $key ], $locale . ': ' . $key );
			}
		}
	}

	/**
	 * provider_max_advance_booking_days のデフォルト値と保存値の取得テスト。
	 */
	public function test_get_settings_max_advance_booking_days(): void {
		$repository = new Settings_Repository();

		$test_cases = [
			[
				'test_condition_name' => '保存値がない場合はデフォルトの365日を返す',
				'conditions'          => [
					'stored_settings' => null,
				],
				'expected'            => 365,
			],
			[
				'test_condition_name' => '保存値が 14 の場合は 14 を返す',
				'conditions'          => [
					'stored_settings' => [
						'provider_max_advance_booking_days' => 14,
					],
				],
				'expected'            => 14,
			],
			[
				'test_condition_name' => '保存値が 0 の場合は 0（無制限）を返す',
				'conditions'          => [
					'stored_settings' => [
						'provider_max_advance_booking_days' => 0,
					],
				],
				'expected'            => 0,
			],
		];

		foreach ( $test_cases as $case ) {
			if ( null === $case['conditions']['stored_settings'] ) {
				delete_option( Settings_Repository::OPTION_KEY );
			} else {
				update_option( Settings_Repository::OPTION_KEY, $case['conditions']['stored_settings'] );
			}

			$settings = $repository->get_settings();

			$this->assertSame(
				$case['expected'],
				$settings['provider_max_advance_booking_days'],
				$case['test_condition_name']
			);
		}
	}
}
