<?php
/**
 * お客様メールの案内設定。
 *
 * @package VKBookingManager
 */

declare( strict_types=1 );

namespace VKBookingManager\ProviderSettings;

use VKBookingManager\Common\Booking_Custom_Fields;
use VKBookingManager\Multilingual\Multilingual_Labels;

/** 案内の保存形式とメール向けの選択を管理する。 */
class Email_Guidance {
	public const KEY              = 'email_guidance_items';
	public const SUBMITTED_KEY    = 'email_guidance_items_submitted';
	public const TRANSLATIONS_KEY = 'email_guidance_translations';
	public const TARGETS          = array( 'pending_customer', 'confirmed_customer', 'reminder_customer', 'cancelled_customer' );

	/**
	 * 入力した組を安全な保存形式に揃える。
	 *
	 * @param mixed $raw 入力した組。
	 * @return array<int,array<string,mixed>> 保存する組。
	 */
	public static function sanitize( $raw ): array {
		$items = array();
		$seen  = array();
		if ( ! is_array( $raw ) ) {
			return $items;
		}
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = $row['id'] ?? '';
			if ( ! Booking_Custom_Fields::is_valid_id( $id ) || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ]  = true;
			$text         = self::clean_text( $row['text'] ?? '' );
			$targets      = array_values( array_intersect( self::TARGETS, array_filter( is_array( $row['targets'] ?? null ) ? $row['targets'] : array(), 'is_string' ) ) );
			$translations = array();
			foreach ( is_array( $row['translations'] ?? null ) ? $row['translations'] : array() as $locale => $value ) {
				$locale = Multilingual_Labels::sanitize_locale( $locale );
				if ( '' !== $locale ) {
					$translated = self::clean_text( $value );
					if ( '' !== $translated ) {
						$translations[ $locale ] = $translated;
					}
				}
			}
			if ( '' !== $text || array() !== $translations ) {
				$items[] = compact( 'id', 'text', 'targets', 'translations' );
			}
		}
		return $items;
	}

	/**
	 * 改行を保ちつつ文章を 1000 文字に制限する。
	 *
	 * @param mixed $value 入力値。
	 * @return string 本文。
	 */
	public static function clean_text( $value ): string {
		$text = sanitize_textarea_field( is_string( $value ) ? $value : '' );
		return mb_substr( $text, 0, 1000 );
	}

	/**
	 * 多言語タブから届いた訳だけを既存の組へ適用する。
	 *
	 * @param mixed $items 保存済みの組。
	 * @param mixed $raw 訳の入力。
	 * @return array 更新した組。
	 */
	public static function merge_translations( $items, $raw ): array {
		$items = self::sanitize( $items );
		if ( ! is_array( $raw ) ) {
			return $items;
		}
		foreach ( $items as &$item ) {
			$id = $item['id'];
			foreach ( $raw as $locale => $values ) {
				$locale = Multilingual_Labels::sanitize_locale( $locale );
				if ( '' === $locale || ! is_array( $values ) || ! array_key_exists( $id, $values ) ) {
					continue;
				}
				$value = self::clean_text( $values[ $id ] );
				if ( '' === $value ) {
					unset( $item['translations'][ $locale ] );
				} else {
					$item['translations'][ $locale ] = $value;
				}
			}
		}
		unset( $item );
		return self::sanitize( $items );
	}

	/**
	 * 指定の通知に載せる文章を並び順で返す。
	 *
	 * @param array  $items 組。
	 * @param string $target 通知種別。
	 * @param string $locale メール言語。
	 * @return string[] 文章。
	 */
	public static function texts_for( array $items, string $target, string $locale ): array {
		$texts = array();
		if ( ! in_array( $target, self::TARGETS, true ) ) {
			return $texts;
		}
		foreach ( self::sanitize( $items ) as $item ) {
			if ( ! in_array( $target, $item['targets'], true ) ) {
				continue;
			}
			$text = $item['translations'][ $locale ] ?? $item['text'];
			if ( '' !== trim( $text ) ) {
				$texts[] = $text;
			}
		}
		return $texts;
	}
}
